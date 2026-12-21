<?php declare(strict_types=1);

namespace BlueExpress\Shipping\Model\Telemetry;

use BlueExpress\Shipping\Model\Http\RequestSigner;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * TelemetrÃ­a de errores del plugin. Nunca lanza ni propaga nada: loguea local
 * y envÃ­a a /v1/plugin-errors en lote (timeout 1 s) al cierre del request.
 */
class ErrorReporter
{
    const PATH = '/v1/plugin-errors';
    const MAX_EVENTS = 20;
    const TIMEOUT = 1.0;
    const TRACE_LIMIT = 4096;
    const MESSAGE_LIMIT = 500;

    /** Claves de contexto permitidas (sin PII). */
    private static $contextKeys = [
        'endpoint', 'httpStatus', 'carrier', 'serviceType', 'requestId', 'orderId', 'incrementId',
    ];

    /** @var LoggerInterface */
    private $logger;

    /** @var RequestSigner */
    private $signer;

    /** @var StoreManagerInterface */
    private $storeManager;

    /** @var ClientInterface */
    private $http;

    /** @var bool */
    private $autoFlush;

    /** @var bool */
    private $busy = false;

    /** @var bool */
    private $shutdownRegistered = false;

    /** @var array */
    private $queue = [];

    /** @var array<string,bool> */
    private $seen = [];

    /** @var string */
    private $requestId;

    public function __construct(
        LoggerInterface $logger,
        RequestSigner $signer,
        StoreManagerInterface $storeManager,
        ?ClientInterface $http = null,
        bool $autoFlush = true
    ) {
        $this->logger = $logger;
        $this->signer = $signer;
        $this->storeManager = $storeManager;
        $this->http = $http ?: new Client();
        $this->autoFlush = $autoFlush;
        $this->requestId = $signer->newRequestId();
    }

    /**
     * @param string $code Constante de ErrorCodes
     * @param array $context endpoint, httpStatus, carrier, serviceType, requestId, orderId, incrementId, detail
     */
    public function report(string $code, array $context = [], ?\Throwable $e = null): void
    {
        if ($this->busy) {
            return;
        }
        $this->busy = true;
        try {
            $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1);
            $event = $this->buildEvent($code, $context, $e, $caller[0] ?? []);
            $key = $this->dedupeKey($event);
            if (isset($this->seen[$key])) {
                return;
            }
            $this->seen[$key] = true;
            $this->logLocal($event);
            $this->enqueue($event);
        } catch (\Throwable $ignored) {
            // la telemetrÃ­a jamÃ¡s debe afectar al flujo principal
        } finally {
            $this->busy = false;
        }
    }

    /**
     * Situaciones normales (datos incompletos, sin cobertura): solo log debug, sin telemetria.
     */
    public function debug(string $message, array $context = []): void
    {
        try {
            $this->logger->debug('[bluex] ' . $this->scrub($message, self::MESSAGE_LIMIT), $context);
        } catch (\Throwable $ignored) {
            // nunca afectar al flujo principal
        }
    }

    /**
     * EnvÃ­a los eventos pendientes. Se invoca solo al cierre del request.
     */
    public function flush(): void
    {
        if ($this->busy || !$this->queue) {
            return;
        }
        $events = $this->queue;
        $this->queue = [];
        if (!$this->signer->isConfigured()) {
            return;
        }
        $this->busy = true;
        try {
            $shop = $this->shop();
            $body = json_encode([
                'events' => $events,
                'meta' => [
                    'pluginVersion' => $this->signer->pluginVersion(),
                    'magentoVersion' => $this->signer->magentoVersion(),
                    'phpVersion' => PHP_VERSION,
                    'env' => $this->signer->env(),
                    'shop' => $shop,
                ],
            ], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $this->http->request('POST', $this->signer->baseUrl() . self::PATH, [
                'headers' => $this->signer->headers(self::PATH, $shop, $this->requestId),
                'body' => $body,
                'http_errors' => false,
                'connect_timeout' => self::TIMEOUT,
                'timeout' => self::TIMEOUT,
            ]);
        } catch (\Throwable $ignored) {
            // sin reintentos ni recursiÃ³n
        } finally {
            $this->busy = false;
        }
    }

    private function buildEvent(string $code, array $context, ?\Throwable $e, array $caller): array
    {
        $message = ErrorCodes::message($code);
        if (isset($context['detail']) && is_scalar($context['detail'])) {
            $message .= ' - ' . $context['detail'];
        }
        if ($e !== null) {
            $message .= ' - ' . $e->getMessage();
        }
        $file = $e !== null ? $e->getFile() : (string)($caller['file'] ?? '');
        $line = $e !== null ? $e->getLine() : (int)($caller['line'] ?? 0);

        $ctx = [];
        foreach (self::$contextKeys as $k) {
            if (isset($context[$k]) && is_scalar($context[$k])) {
                $ctx[$k] = is_string($context[$k]) ? ($k === 'requestId' ? substr(preg_replace('/[^A-Za-z0-9\-]/', '', $context[$k]), 0, 64) : $this->scrub($context[$k], 200)) : $context[$k];
            }
        }
        if (!isset($ctx['requestId'])) {
            $ctx['requestId'] = $this->requestId;
        }

        $event = [
            'level' => ErrorCodes::level($code),
            'errorCode' => $code,
            'message' => $this->scrub($message, self::MESSAGE_LIMIT),
            'exceptionClass' => $e !== null ? get_class($e) : '',
            'file' => basename($file),
            'line' => $line,
            'context' => $ctx,
            'occurredAt' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
        if ($e !== null) {
            $event['trace'] = $this->scrub($e->getTraceAsString(), self::TRACE_LIMIT);
        }
        return $event;
    }

    private function dedupeKey(array $event): string
    {
        $c = $event['context'];
        return implode('|', [
            $event['errorCode'],
            $c['endpoint'] ?? '',
            $c['carrier'] ?? '',
            $c['serviceType'] ?? '',
            $c['httpStatus'] ?? '',
            $c['orderId'] ?? '',
            $event['exceptionClass'] !== '' ? $event['file'] : '',
            $event['exceptionClass'] !== '' ? $event['line'] : '',
            $event['exceptionClass'],
        ]);
    }

    private function logLocal(array $event): void
    {
        $context = [
            'errorCode' => $event['errorCode'],
            'requestId' => $event['context']['requestId'],
            'context' => $event['context'],
        ];
        $message = '[' . $event['errorCode'] . '] ' . $event['message'];
        if ($event['level'] === 'warn') {
            $this->logger->warning($message, $context);
        } else {
            $this->logger->error($message, $context);
        }
    }

    private function enqueue(array $event): void
    {
        if (count($this->queue) >= self::MAX_EVENTS) {
            return;
        }
        $this->queue[] = $event;
        if ($this->autoFlush && !$this->shutdownRegistered) {
            $this->shutdownRegistered = true;
            register_shutdown_function([$this, 'flush']);
        }
    }

    private function shop(): string
    {
        try {
            return (string)$this->storeManager->getStore()->getBaseUrl();
        } catch (\Throwable $e) {
            return '';
        }
    }

    private function scrub(string $text, int $limit): string
    {
        $patterns = [
            '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/' => '[email]',
            '/\b\d{1,2}\.?\d{3}\.?\d{3}-[\dkK]\b/' => '[rut]',
            '/\+?\d[\d\s().\-]{7,}\d/' => '[phone]',
            '/\b(?:Bearer\s+)?[A-Za-z0-9_\-]{32,}\b/' => '[token]',
        ];
        $clean = preg_replace(array_keys($patterns), array_values($patterns), $text);
        $clean = $clean === null ? '' : $clean;
        return strlen($clean) > $limit ? substr($clean, 0, $limit) : $clean;
    }
}
