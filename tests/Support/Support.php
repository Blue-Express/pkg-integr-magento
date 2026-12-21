<?php

namespace BlueExpress\Shipping\Tests\Support;

use BlueExpress\Shipping\Helper\Data as HelperBX;
use BlueExpress\Shipping\Model\Blueservice;
use BlueExpress\Shipping\Model\Http\OrchestratorClient;
use BlueExpress\Shipping\Model\Http\RequestSigner;
use BlueExpress\Shipping\Model\RateQuoteCache;
use BlueExpress\Shipping\Model\Telemetry\ErrorReporter;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\AbstractLogger;

class MemoryLogger extends AbstractLogger
{
    public $records = [];

    public function log($level, $message, array $context = []): void
    {
        $this->records[] = [$level, (string)$message, $context];
    }

    /** Logs de nivel warning o superior */
    public function serious(): array
    {
        return array_values(array_filter($this->records, static function ($record) {
            return in_array($record[0], ['warning', 'error', 'critical', 'alert', 'emergency'], true);
        }));
    }
}

class FakeScopeConfig implements ScopeConfigInterface
{
    public $values;

    public function __construct(array $values = [])
    {
        $this->values = $values;
    }

    public function getValue($path, $scopeType = 'default', $scopeCode = null)
    {
        return $this->values[$path] ?? null;
    }

    public function isSetFlag($path, $scopeType = 'default', $scopeCode = null)
    {
        return !empty($this->values[$path]);
    }
}

class FakeStoreManager implements StoreManagerInterface
{
    public function getStore($storeId = null)
    {
        return new class {
            public function getBaseUrl($type = null)
            {
                return 'https://shop.test/';
            }
        };
    }
}

class FakeMetadata implements ProductMetadataInterface
{
    public function getVersion()
    {
        return '2.4.7';
    }
}

/**
 * Arma el grafo de objetos con Guzzle MockHandler (orquestador, telemetria y ordenes por separado).
 */
class Harness
{
    public $logger;
    public $signer;
    public $reporter;
    public $client;
    public $blueservice;
    public $quoteCache;
    public $config;
    public $history = [];
    public $telemetryHistory = [];
    public $orderHistory = [];

    /** Cantidad de eventos que se enviarian a v1/plugin-errors */
    public function telemetryEvents(): int
    {
        $before = count($this->telemetryHistory);
        $this->reporter->flush();
        if (count($this->telemetryHistory) === $before) {
            return 0;
        }
        $payload = json_decode((string)$this->telemetryHistory[$before]['request']->getBody(), true);
        return count($payload['events']);
    }

    public function __construct(array $orchestratorQueue, array $signerConfig = [], array $orderQueue = [])
    {
        $this->logger = new MemoryLogger();
        $this->signer = new RequestSigner(new FakeMetadata(), $signerConfig + [
            'url' => 'https://orch.test/base/',
            'apiKey' => 'gateway-key',
            'env' => 'qa',
            'version' => '1.1.0',
        ]);
        $this->reporter = new ErrorReporter(
            $this->logger,
            $this->signer,
            new FakeStoreManager(),
            $this->mockClient([new Response(200, [], '{"success":true}')], $this->telemetryHistory),
            false
        );
        $this->client = new OrchestratorClient(
            $this->signer,
            $this->reporter,
            $this->mockClient($orchestratorQueue, $this->history)
        );
        $this->config = new FakeScopeConfig([
            'carriers/bluexpress/bxapiKey' => 'legacy-key',
            'carriers/bluexpress/urlBx' => 'https://legacy.test',
        ]);
        $this->blueservice = new Blueservice(
            new HelperBX($this->config),
            $this->logger,
            $this->client,
            $this->reporter,
            $this->mockClient($orderQueue, $this->orderHistory)
        );
        $this->quoteCache = new RateQuoteCache($this->blueservice);
    }

    private function mockClient(array $queue, array &$history): Client
    {
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($history));
        return new Client(['handler' => $stack]);
    }
}
