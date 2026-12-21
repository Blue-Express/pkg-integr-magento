<?php

namespace BlueExpress\Shipping\Tests;

use BlueExpress\Shipping\Model\Telemetry\ErrorCodes;
use BlueExpress\Shipping\Tests\Support\Harness;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class ErrorReporterTest extends TestCase
{
    public function testScrubsPiiAndSendsBatch(): void
    {
        $h = new Harness([]);
        $h->reporter->report(
            ErrorCodes::PHP_EXCEPTION,
            ['endpoint' => '/v1/geo', 'orderId' => 5, 'requestId' => 'abc123', 'email' => 'x@y.cl'],
            new \RuntimeException('fallo para juan@correo.cl tel +56 9 1234 5678 rut 12.345.678-9')
        );
        $h->reporter->flush();

        $this->assertCount(1, $h->telemetryHistory);
        $request = $h->telemetryHistory[0]['request'];
        $this->assertSame('/base/v1/plugin-errors', $request->getUri()->getPath());
        $payload = json_decode((string)$request->getBody(), true);
        $event = $payload['events'][0];
        $this->assertSame('error', $event['level']);
        $this->assertSame('BXM_PHP_EXCEPTION', $event['errorCode']);
        $this->assertSame('RuntimeException', $event['exceptionClass']);
        $this->assertStringNotContainsString('juan@correo.cl', $event['message']);
        $this->assertStringNotContainsString('5678', $event['message']);
        $this->assertStringNotContainsString('12.345.678', $event['message']);
        $this->assertArrayNotHasKey('email', $event['context']);
        $this->assertSame('abc123', $event['context']['requestId']);
        $this->assertSame('https://shop.test/', $payload['meta']['shop']);
        $this->assertSame('qa', $payload['meta']['env']);
        $this->assertLessThanOrEqual(4096, strlen($event['trace']));
    }

    public function testLocalLogIncludesCodeAndRequestId(): void
    {
        $h = new Harness([]);
        $h->reporter->report(ErrorCodes::HTTP_STATUS, ['requestId' => 'rid9']);
        [$level, $message, $context] = $h->logger->records[0];
        $this->assertSame('error', $level);
        $this->assertStringContainsString('BXM_HTTP_STATUS', $message);
        $this->assertSame('rid9', $context['requestId']);
        $this->assertSame('BXM_HTTP_STATUS', $context['errorCode']);
    }

    public function testDedupeAndMaxTwentyEvents(): void
    {
        $h = new Harness([]);
        $h->reporter->report(ErrorCodes::HTTP_STATUS, ['endpoint' => '/v1/geo']);
        $h->reporter->report(ErrorCodes::HTTP_STATUS, ['endpoint' => '/v1/geo']);
        $this->assertCount(1, $h->logger->records);
        for ($i = 0; $i < 30; $i++) {
            $h->reporter->report(ErrorCodes::HTTP_STATUS, ['endpoint' => '/v1/geo', 'httpStatus' => 500 + $i]);
        }
        $h->reporter->flush();
        $payload = json_decode((string)$h->telemetryHistory[0]['request']->getBody(), true);
        $this->assertCount(20, $payload['events']);
    }

    public function testFlushFailureNeverThrowsAndDoesNotRecurse(): void
    {
        $h = new Harness([]);
        // la cola del mock de telemetria solo tiene 1 respuesta: la 2a llamada lanza dentro de flush
        $h->reporter->report(ErrorCodes::BAD_JSON);
        $h->reporter->flush();
        $h->reporter->report(ErrorCodes::HTTP_STATUS);
        $h->reporter->flush();
        $this->assertCount(2, $h->logger->records);
    }

    public function testUnconfiguredOnlyLogsLocally(): void
    {
        $h = new Harness([], ['apiKey' => 'PON_AQUI_API_KEY']);
        $h->reporter->report(ErrorCodes::CONFIG_MISSING);
        $h->reporter->flush();
        $this->assertCount(1, $h->logger->records);
        $this->assertCount(0, $h->telemetryHistory);
    }

    public function testApiKeyNeverLeaksToLogsOrTelemetry(): void
    {
        $h = new Harness([new Response(500, [], 'boom')], ['apiKey' => 'sup3r-key-xyz']);
        $h->client->geo(['address' => 'x', 'shop' => 's']);
        $h->reporter->flush();
        $logs = json_encode($h->logger->records);
        $telemetry = (string)$h->telemetryHistory[0]['request']->getBody();
        foreach (['sup3r-key-xyz'] as $secret) {
            $this->assertStringNotContainsString($secret, $logs);
            $this->assertStringNotContainsString($secret, $telemetry);
        }
    }

    public function testOrderWebhookFailureNeverThrowsAndReportsOrderIds(): void
    {
        $h = new Harness([], [], [new Response(500, [], '<html/>')]);
        $this->assertSame('', $h->blueservice->getBXNewOrder(['orderId' => 10, 'incrementId' => '000010']));
        $h->reporter->flush();
        $event = json_decode((string)$h->telemetryHistory[0]['request']->getBody(), true)['events'][0];
        $this->assertSame('BXM_ORDER_WEBHOOK_FAILED', $event['errorCode']);
        $this->assertSame(10, $event['context']['orderId']);
        $this->assertSame('000010', $event['context']['incrementId']);
        $this->assertSame('https://legacy.test/api/integr/magento-wh/v1', (string)$h->orderHistory[0]['request']->getUri());
        $this->assertSame('legacy-key', $h->orderHistory[0]['request']->getHeaderLine('apikey'));
    }

    public function testOrderWebhookExceptionIsSwallowed(): void
    {
        $h = new Harness([], [], []);
        $this->assertSame('', $h->blueservice->getBXOrder(['orderId' => 1]));
        $this->assertSame('BXM_ORDER_WEBHOOK_FAILED', $h->logger->records[0][2]['errorCode']);
    }
}
