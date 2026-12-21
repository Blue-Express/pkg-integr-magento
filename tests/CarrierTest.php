<?php

namespace BlueExpress\Shipping\Tests;

use BlueExpress\Shipping\Model\Carrier\ShippingEx;
use BlueExpress\Shipping\Model\Carrier\ShippingMd;
use BlueExpress\Shipping\Model\Carrier\ShippingPt;
use BlueExpress\Shipping\Tests\Support\FakeStoreManager;
use BlueExpress\Shipping\Tests\Support\Harness;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Magento\Directory\Model\Region;
use Magento\Directory\Model\RegionFactory;
use Magento\Quote\Model\Quote\Address\RateRequest;
use Magento\Quote\Model\Quote\Address\RateResult\ErrorFactory;
use Magento\Quote\Model\Quote\Address\RateResult\MethodFactory;
use Magento\Shipping\Model\Rate\ResultFactory;
use PHPUnit\Framework\TestCase;

class CarrierTest extends TestCase
{
    private function rates(): Response
    {
        return new Response(200, [], json_encode(['success' => true, 'pickup' => false, 'rates' => [
            ['serviceType' => 'EX', 'methodTitle' => 'Express', 'carrierTitle' => '2 dias', 'title' => 'Express', 'promiseDay' => '2 dias', 'total' => 3500.9, 'currency' => 'CLP', 'familiaProducto' => 'PAQU'],
            ['serviceType' => 'PY', 'methodTitle' => 'Agencia Centro', 'carrierTitle' => 'Agencia Centro', 'title' => 'Prioritario', 'promiseDay' => '1 dia', 'total' => 4500, 'currency' => 'CLP', 'familiaProducto' => 'PUDO'],
            ['serviceType' => 'MD', 'methodTitle' => 'Same day', 'carrierTitle' => 'hoy', 'title' => 'Same day', 'promiseDay' => 'hoy', 'total' => 0, 'currency' => 'CLP', 'familiaProducto' => 'PAQU'],
        ], 'errors' => []]));
    }
    private function carrier(string $class, Harness $h, array $extraConfig = [])
    {
        Region::$codes = [1 => 'CL-RM', 2 => 'CL-VS'];
        $h->config->values += $extraConfig + [
            'general/country/default' => 'CL',
            'general/store_information/city' => 'Santiago',
            'general/store_information/region_id' => 1,
            'carriers/bxexpress/active' => 1,
            'carriers/bxprioritario/active' => 1,
            'carriers/bxsameday/active' => 1,
        ];
        return new $class(
            $h->config,
            new ErrorFactory(),
            $h->logger,
            new ResultFactory(),
            new MethodFactory(),
            $h->quoteCache,
            $h->reporter,
            new FakeStoreManager(),
            new RegionFactory()
        );
    }

    private function request(array $items = null): RateRequest
    {
        return new RateRequest([
            'destCity' => 'Valparaiso',
            'destRegionId' => 2,
            'destStreet' => 'Calle 1 - AG123',
            'allItems' => $items ?? [$this->item(['height' => '12,5', 'large' => '30', 'width' => '20'], 2.9, 3)],
        ]);
    }

    private function item(array $dims, $weight, $qty)
    {
        $product = new class($dims, $weight) {
            private $dims;
            private $weight;
            public function __construct($dims, $weight)
            {
                $this->dims = $dims;
                $this->weight = $weight;
            }
            public function getResource()
            {
                $dims = $this->dims;
                return new class($dims) {
                    private $dims;
                    public function __construct($dims)
                    {
                        $this->dims = $dims;
                    }
                    public function getAttributeRawValue($id, $attribute, $store)
                    {
                        return $this->dims[$attribute] ?? null;
                    }
                };
            }
            public function getId() { return 1; }
            public function getStoreId() { return 1; }
            public function getWeight() { return $this->weight; }
        };
        return new class($product, $qty) {
            private $product;
            private $qty;
            public function __construct($product, $qty)
            {
                $this->product = $product;
                $this->qty = $qty;
            }
            public function getProductType() { return 'simple'; }
            public function getProduct() { return $this->product; }
            public function getParentItem() { return null; }
            public function getQty() { return $this->qty; }
        };
    }

    public function testBultosCharacterizationKeepsKnownQuirks(): void
    {
        $h = new Harness([]);
        $bultos = $this->carrier(ShippingEx::class, $h)->getProductBx([
            $this->item(['height' => '12,5', 'large' => '30', 'width' => '20'], 2.9, 3),
            $this->item([], 0.4, 1),
        ]);
        // largo = height, alto = large, peso truncado a int, default 10
        $this->assertSame([
            ['largo' => 12.5, 'ancho' => 20.0, 'alto' => 30.0, 'pesoFisico' => 2, 'cantidad' => 3],
            ['largo' => 10, 'ancho' => 10, 'alto' => 10, 'pesoFisico' => 0, 'cantidad' => 1],
        ], $bultos);
    }

    public function testThreeCarriersShareOneCallAndSendExactPayload(): void
    {
        $h = new Harness([$this->rates()]);
        $request = $this->request();

        $ex = $this->carrier(ShippingEx::class, $h)->collectRates($request);
        $py = $this->carrier(ShippingPt::class, $h)->collectRates($request);
        $md = $this->carrier(ShippingMd::class, $h)->collectRates($request);

        $this->assertCount(1, $h->history);
        $this->assertSame(3500, $ex->methods[0]->data['price']);
        $this->assertSame(3500, $ex->methods[0]->data['cost']);
        $this->assertSame('Express', $ex->methods[0]->data['methodTitle']);
        $this->assertSame('2 dias', $ex->methods[0]->data['carrierTitle']);
        $this->assertSame('bxexpress', $ex->methods[0]->data['carrier']);
        $this->assertSame(4500, $py->methods[0]->data['price']);
        $this->assertSame('Agencia Centro', $py->methods[0]->data['methodTitle']);
        $this->assertSame('Agencia Centro', $py->methods[0]->data['carrierTitle']);
        $this->assertFalse($md); // total 0 => no aparece

        $http = $h->history[0]['request'];
        $this->assertSame('/base/v1/pricing', $http->getUri()->getPath());
        $this->assertSame('', $http->getHeaderLine('apikey'));
        $this->assertEquals([
            'origin' => ['city' => 'Santiago', 'regionCode' => 'CL-RM'],
            'destination' => ['city' => 'Valparaiso', 'regionCode' => 'CL-VS', 'street' => 'Calle 1 - AG123'],
            'country' => 'CL',
            'domain' => 'https://shop.test/',
            'serviceTypes' => ['EX', 'PY', 'MD'],
            'bultos' => [['largo' => 12.5, 'ancho' => 20.0, 'alto' => 30.0, 'pesoFisico' => 2, 'cantidad' => 3]],
        ], json_decode((string)$http->getBody(), true));
    }

    public function testOnlyActiveCarriersAreSentAndInactiveReturnsFalse(): void
    {
        $h = new Harness([$this->rates()]);
        $ex = $this->carrier(ShippingEx::class, $h, ['carriers/bxprioritario/active' => 0, 'carriers/bxsameday/active' => 0]);
        $this->assertNotFalse($ex->collectRates($this->request()));
        $this->assertSame(['EX'], json_decode((string)$h->history[0]['request']->getBody(), true)['serviceTypes']);

        $this->assertFalse($this->carrier(ShippingPt::class, $h)->collectRates($this->request()));
        $this->assertCount(1, $h->history);
    }

    public function testNonChileanCountryIsSentAsIsWithoutLocalCheck(): void
    {
        $h = new Harness([$this->rates()]);
        $this->carrier(ShippingEx::class, $h, ['general/country/default' => 'AR'])->collectRates($this->request());
        $this->assertSame('AR', json_decode((string)$h->history[0]['request']->getBody(), true)['country']);
    }

    public function testCarrierHiddenWhenItsRateIsMissing(): void
    {
        $only = new Response(200, [], json_encode(['success' => true, 'rates' => [
            ['serviceType' => 'EX', 'methodTitle' => 'E', 'carrierTitle' => 'C', 'total' => 100],
        ]]));
        $h = new Harness([$only]);
        $this->assertNotFalse($this->carrier(ShippingEx::class, $h)->collectRates($this->request()));
        $this->assertFalse($this->carrier(ShippingPt::class, $h)->collectRates($this->request()));
        $this->assertCount(1, $h->history);
    }

    public function failures(): array
    {
        return [
            'timeout' => [[new ConnectException('timed out', new Request('POST', '/'))]],
            '500 html' => [[new Response(500, [], '<html/>')]],
            '502 html' => [[new Response(502, [], '<html/>')]],
            '429' => [[new Response(429, [], 'slow down')]],
            'bad json' => [[new Response(200, [], 'oops')]],
            'empty body' => [[new Response(200, [], '')]],
            'backend technical error' => [[new Response(200, [], '{"success":false,"errorCode":"MGT_PRC_UPSTREAM_ERROR","rates":[]}')]],
            '400 payload' => [[new Response(400, [], '{"success":false,"errorCode":"MGT_VAL_INVALID_PAYLOAD"}')]],
            '401 auth' => [[new Response(401, [], '{"success":false,"errorCode":"MGT_AUTH_INVALID"}')]],
            '503 overload' => [[new Response(503, [], '{"success":false,"errorCode":"MGT_OVERLOAD","rates":[]}')]],
            '504 timeout' => [[new Response(504, [], '{"success":false,"errorCode":"MGT_PRC_TIMEOUT","rates":[]}')]],
            'rates missing' => [[new Response(200, [], '{"success":true}')]],
        ];
    }

    /** @dataProvider failures */
    public function testTechnicalFailureHidesAllCarriersAndReportsExactlyOneEvent(array $queue): void
    {
        $h = new Harness($queue);
        foreach ([ShippingEx::class, ShippingPt::class, ShippingMd::class] as $class) {
            $result = $this->carrier($class, $h)->collectRates($this->request());
            $this->assertFalse($result);
        }
        $this->assertCount(1, $h->history);
        $this->assertSame(1, $h->telemetryEvents());
    }

    public function expectedBackendResponses(): array
    {
        $rates = '{"success":false,"errorCode":"%s","requestId":"r","pickup":false,"rates":[],"errors":[]}';
        return [
            'incomplete input' => [new Response(200, [], sprintf($rates, 'MGT_VAL_INCOMPLETE_INPUT'))],
            'geo not found' => [new Response(200, [], sprintf($rates, 'MGT_GEO_NOT_FOUND'))],
            'no rates' => [new Response(200, [], sprintf($rates, 'MGT_PRC_NO_RATES'))],
            '404 geo not found' => [new Response(404, [], sprintf($rates, 'MGT_GEO_NOT_FOUND'))],
            '422 invalid input' => [new Response(422, [], sprintf($rates, 'MGT_PRC_INVALID_INPUT'))],
            'success without rates' => [new Response(200, [], '{"success":true,"rates":[],"errors":[]}')],
        ];
    }

    /** @dataProvider expectedBackendResponses */
    public function testNoCoverageHidesCarrierSilently(Response $response): void
    {
        $h = new Harness([$response]);
        $this->assertFalse($this->carrier(ShippingEx::class, $h)->collectRates($this->request()));
        $this->assertSame([], $h->logger->serious());
        $this->assertSame(0, $h->telemetryEvents());
    }

    public function incompleteRequests(): array
    {
        return [
            'no dest city' => [['destCity' => '']],
            'blank dest city' => [['destCity' => '   ']],
            'no dest region' => [['destRegionId' => null]],
            'no items' => [['allItems' => []]],
        ];
    }

    /** @dataProvider incompleteRequests */
    public function testIncompleteCheckoutDataDoesNotCallBackendNorReport(array $override): void
    {
        $h = new Harness([$this->rates()]);
        $request = new RateRequest($override + [
            'destCity' => 'Valparaiso',
            'destRegionId' => 2,
            'destStreet' => 'Calle 1',
            'allItems' => [$this->item(['height' => '10', 'large' => '10', 'width' => '10'], 1, 1)],
        ]);
        $this->assertFalse($this->carrier(ShippingEx::class, $h)->collectRates($request));
        $this->assertCount(0, $h->history);
        $this->assertSame([], $h->logger->serious());
        $this->assertSame(0, $h->telemetryEvents());
    }

    public function testMissingOriginConfigDoesNotCallBackendNorReport(): void
    {
        $h = new Harness([$this->rates()]);
        $carrier = $this->carrier(ShippingEx::class, $h, ['general/store_information/city' => '']);
        $this->assertFalse($carrier->collectRates($this->request()));
        $this->assertCount(0, $h->history);
        $this->assertSame([], $h->logger->serious());
        $this->assertSame(0, $h->telemetryEvents());
    }

    public function testUnexpectedExceptionIsContained(): void
    {
        $h = new Harness([]);
        $carrier = $this->carrier(ShippingEx::class, $h);
        $broken = new RateRequest(['destCity' => 'X', 'destRegionId' => 2, 'allItems' => [new \stdClass()]]);
        $this->assertFalse($carrier->collectRates($broken));
    }
}