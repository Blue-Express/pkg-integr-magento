<?php

namespace BlueExpress\Shipping\Tests;

use BlueExpress\Shipping\Tests\Support\Harness;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class OrchestratorClientTest extends TestCase
{
    private const GEO = ['address' => 'Santiago', 'type' => 'shopify', 'shop' => 'https://shop.test/', 'regionCode' => 'RM', 'agencyId' => null];
    private const PRICING = ['domain' => 'https://shop.test/', 'bultos' => []];

    public function badResponses(): array
    {
        return [
            'timeout' => [new ConnectException('cURL error 28: Operation timed out', new Request('POST', '/')), 'BXM_HTTP_TIMEOUT'],
            '500 html' => [new Response(500, [], '<html>Internal Server Error</html>'), 'BXM_HTTP_STATUS'],
            '502 html' => [new Response(502, [], '<html>Bad Gateway</html>'), 'BXM_HTTP_STATUS'],
            '429' => [new Response(429, [], '{"message":"Too Many Requests"}'), 'BXM_HTTP_STATUS'],
            'invalid json' => [new Response(200, [], '{not json'), 'BXM_BAD_JSON'],
            'empty body' => [new Response(200, [], ''), 'BXM_BAD_JSON'],
            'json without success' => [new Response(200, [], '{"data":{"districtCode":"X"}}'), 'BXM_BAD_JSON'],
            'json scalar' => [new Response(200, [], '"ok"'), 'BXM_BAD_JSON'],
        ];
    }

    /** @dataProvider badResponses */
    public function testGeoNeverThrowsAndReturnsEmpty($response, string $code): void
    {
        $h = new Harness([$response]);
        $this->assertSame([], $h->client->geo(self::GEO));
        $this->assertSame($code, $this->reportedCodes($h)[0]);
    }

    /** @dataProvider badResponses */
    public function testPricingNeverThrowsAndReturnsEmpty($response, string $code): void
    {
        $h = new Harness([$response]);
        $this->assertSame(['pickup' => false, 'rates' => [], 'errors' => []], $h->client->pricing(self::PRICING));
        $this->assertSame($code, $this->reportedCodes($h)[0]);
    }

    public function testGeoMissingKeysIsTechnicalFailure(): void
    {
        $bodies = [
            '{"success":true}',
            '{"success":true,"data":[]}',
            '{"success":true,"data":{"regionCode":"RM"}}',
            '{"success":true,"data":{"districtCode":""}}',
        ];
        foreach ($bodies as $body) {
            $h = new Harness([new Response(200, [], $body)]);
            $this->assertSame([], $h->client->geo(self::GEO), $body);
            $this->assertSame(['BXM_MISSING_KEY'], $this->reportedCodes($h));
            $this->assertSame(1, $h->telemetryEvents());
        }
    }

    private function envelope(string $errorCode, int $status): Response
    {
        return new Response($status, [], json_encode([
            'success' => false, 'errorCode' => $errorCode, 'requestId' => 'rid-' . $status,
            'serverTime' => time(), 'data' => new \stdClass(), 'rates' => [], 'errors' => [],
        ]));
    }

    public function expectedBackendFailures(): array
    {
        return [
            '200 incomplete' => ['MGT_VAL_INCOMPLETE_INPUT', 200],
            '200 no rates' => ['MGT_PRC_NO_RATES', 200],
            '404 geo not found' => ['MGT_GEO_NOT_FOUND', 404],
            '422 invalid input' => ['MGT_PRC_INVALID_INPUT', 422],
        ];
    }

    /** @dataProvider expectedBackendFailures */
    public function testExpectedBackendFailuresAreSilent(string $errorCode, int $status): void
    {
        $h = new Harness([$this->envelope($errorCode, $status), $this->envelope($errorCode, $status)]);
        $this->assertSame([], $h->client->geo(self::GEO));
        $this->assertSame(['pickup' => false, 'rates' => [], 'errors' => []], $h->client->pricing(self::PRICING));
        $this->assertSame([], $h->logger->serious());
        $this->assertSame(0, $h->telemetryEvents());
    }

    public function technicalBackendFailures(): array
    {
        return [
            '400 invalid payload' => ['MGT_VAL_INVALID_PAYLOAD', 400],
            '401 missing' => ['MGT_AUTH_MISSING', 401],
            '401 invalid' => ['MGT_AUTH_INVALID', 401],
            '401 pricing missing key' => ['MGT_PRC_MISSING_KEY', 401],
            '429 rate limited' => ['MGT_RATE_LIMITED', 429],
            '500 internal' => ['MGT_INTERNAL_ERROR', 500],
            '502 geo upstream' => ['MGT_GEO_UPSTREAM_ERROR', 502],
            '502 prc bad response' => ['MGT_PRC_BAD_RESPONSE', 502],
            '503 overload' => ['MGT_OVERLOAD', 503],
            '504 timeout' => ['MGT_PRC_TIMEOUT', 504],
            '200 unknown error' => ['MGT_SOMETHING_NEW', 200],
        ];
    }

    /** @dataProvider technicalBackendFailures */
    public function testTechnicalBackendFailuresReportOneEventWithStatusAndCode(string $errorCode, int $status): void
    {
        $empty = ['pickup' => false, 'rates' => [], 'errors' => []];

        $h = new Harness([$this->envelope($errorCode, $status)]);
        $this->assertSame($empty, $h->client->pricing(self::PRICING));
        $this->assertSame(['BXM_HTTP_STATUS'], $this->reportedCodes($h));
        $context = $h->logger->serious()[0][2]['context'];
        $this->assertSame($status, $context['httpStatus']);
        $this->assertSame('rid-' . $status, $context['requestId']);
        $this->assertStringContainsString($errorCode, $h->logger->serious()[0][1]);
        $this->assertSame(1, $h->telemetryEvents());

        $h = new Harness([$this->envelope($errorCode, $status)]);
        $this->assertSame([], $h->client->geo(self::GEO));
        $this->assertSame(1, $h->telemetryEvents());
    }

    public function testHtmlBodyWithErrorStatusReturnsEmptyWithoutException(): void
    {
        $h = new Harness([new Response(502, [], '<html><body>Bad Gateway</body></html>')]);
        $this->assertSame(['pickup' => false, 'rates' => [], 'errors' => []], $h->client->pricing(self::PRICING));
        $this->assertSame(['BXM_HTTP_STATUS'], $this->reportedCodes($h));
        $this->assertSame(1, $h->telemetryEvents());
    }

    public function testSuccessWithoutRatesIsNormalAndSilent(): void
    {
        $h = new Harness([new Response(200, [], '{"success":true,"rates":[],"errors":[]}')]);
        $this->assertSame(['pickup' => false, 'rates' => [], 'errors' => []], $h->client->pricing(self::PRICING));
        $this->assertSame([], $h->logger->serious());
        $this->assertSame(0, $h->telemetryEvents());
    }

    public function testPricingMissingKeysAndUnexpectedBackendErrorAreTechnical(): void
    {
        $h = new Harness([new Response(200, [], '{"success":true}')]);
        $this->assertSame(['pickup' => false, 'rates' => [], 'errors' => []], $h->client->pricing(self::PRICING));
        $this->assertSame(['BXM_MISSING_KEY'], $this->reportedCodes($h));
        $this->assertSame(1, $h->telemetryEvents());

        $h = new Harness([new Response(200, [], '{"success":false,"errorCode":"MGT_PRC_UPSTREAM_ERROR","requestId":"r1"}')]);
        $this->assertSame(['pickup' => false, 'rates' => [], 'errors' => []], $h->client->pricing(self::PRICING));
        $this->assertSame(['BXM_HTTP_STATUS'], $this->reportedCodes($h));
        $this->assertSame(1, $h->telemetryEvents());
    }
    public function testGeoSuccessIsNormalized(): void
    {
        $body = '{"success":true,"requestId":"r","serverTime":' . time() . ',"data":{"districtCode":"SCL","regionCode":"RM","pickup":true,"pickupInfo":{"agency_name":"Agencia 1"}}}';
        $h = new Harness([new Response(200, [], $body)]);
        $this->assertSame(
            ['districtCode' => 'SCL', 'regionCode' => 'RM', 'pickup' => true, 'pickupInfo' => ['agency_name' => 'Agencia 1']],
            $h->client->geo(self::GEO)
        );
        $this->assertSame([], $h->logger->records);
    }

    public function testPricingSuccessIsNormalizedAndSignedRequestIsSent(): void
    {
        $body = json_encode(['success' => true, 'requestId' => 'r', 'pickup' => true, 'rates' => [
            ['serviceType' => 'EX', 'methodTitle' => 'Express', 'carrierTitle' => '2 dias', 'title' => 'Express', 'promiseDay' => '2 dias', 'total' => 3500, 'currency' => 'CLP', 'familiaProducto' => 'PUDO'],
            ['serviceType' => 'PY', 'total' => '4200.5'],
        ], 'errors' => [['serviceType' => 'MD', 'errorCode' => 'X'], 'junk']]);
        $h = new Harness([new Response(200, [], $body)]);
        $result = $h->client->pricing(self::PRICING);

        $this->assertCount(2, $result['rates']);
        $this->assertSame(3500.0, $result['rates'][0]['total']);
        $this->assertTrue($result['pickup']);
        $this->assertSame(['Express', '2 dias'], [$result['rates'][0]['methodTitle'], $result['rates'][0]['carrierTitle']]);
        $this->assertSame('', $result['rates'][1]['methodTitle']);
        $this->assertSame([['serviceType' => 'MD', 'errorCode' => 'X']], $result['errors']);

        $request = $h->history[0]['request'];
        $this->assertSame('https://orch.test/base/v1/pricing', (string)$request->getUri());
        $this->assertSame('gateway-key', $request->getHeaderLine('x-api-key'));
        $this->assertSame('', $request->getHeaderLine('apikey'));
        $this->assertSame('https://shop.test/', $request->getHeaderLine('x-shop'));
        $this->assertSame(self::PRICING, json_decode((string)$request->getBody(), true));
    }

    public function testPlaceholderConfigDoesNotCallAndReportsConfigMissing(): void
    {
        $h = new Harness([new Response(200, [], '{"success":true}')], ['url' => 'PON_AQUI_LA_URL']);
        $this->assertSame([], $h->client->geo(self::GEO));
        $this->assertSame(['pickup' => false, 'rates' => [], 'errors' => []], $h->client->pricing(self::PRICING));
        $this->assertCount(0, $h->history);
        $this->assertSame(['BXM_CONFIG_MISSING'], $this->reportedCodes($h));
    }

    private function reportedCodes(Harness $h): array
    {
        return array_map(static function ($record) {
            return $record[2]['errorCode'];
        }, $h->logger->serious());
    }
}
