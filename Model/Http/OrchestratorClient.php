<?php declare(strict_types=1);

namespace BlueExpress\Shipping\Model\Http;

use BlueExpress\Shipping\Model\Telemetry\ErrorCodes;
use BlueExpress\Shipping\Model\Telemetry\ErrorReporter;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;

/**
 * Cliente del orquestador (geo / pricing). Nunca lanza: ante cualquier falla
 * reporta telemetría y devuelve estructuras vacías.
 */
class OrchestratorClient
{
    const GEO_PATH = '/v1/geo';
    const PRICING_PATH = '/v1/pricing';
    const CONNECT_TIMEOUT = 1.5;
    const TIMEOUT = 4.0;
    const BUDGET = 9.0;
    const MIN_REMAINING = 0.3;
    // Pasado este tiempo sin llamadas se considera un nuevo flujo y el presupuesto se reinicia
    const BUDGET_IDLE_RESET = 30.0;

    /** @var RequestSigner */
    private $signer;

    /** @var ErrorReporter */
    private $reporter;

    /** @var ClientInterface */
    private $http;

    /** @var float|null */
    private $budgetStart;

    /** @var float */
    private $lastCall = 0.0;

    public function __construct(
        RequestSigner $signer,
        ErrorReporter $reporter,
        ?ClientInterface $http = null
    ) {
        $this->signer = $signer;
        $this->reporter = $reporter;
        $this->http = $http ?: new Client();
    }

    /**
     * Solo para OrderSaveAfter (distrito/estado de la orden hacia el webhook legacy).
     *
     * @param array $payload {address,type,shop,regionCode,agencyId}
     * @return array {districtCode,regionCode,pickup,pickupInfo} o [] si falla
     */
    public function geo(array $payload): array
    {
        $ctx = ['endpoint' => self::GEO_PATH];
        try {
            $raw = $this->send(self::GEO_PATH, $payload, (string)($payload['shop'] ?? ''), $ctx);
            return $this->normalizeGeo($this->resolve($raw, $ctx), $ctx);
        } catch (\Throwable $e) {
            $this->reporter->report(ErrorCodes::PHP_EXCEPTION, $ctx, $e);
            return [];
        }
    }

    /**
     * @param array $payload {origin,destination,country,domain,serviceTypes,bultos,cartTotal?}
     * @return array {pickup: bool, rates: array[], errors: array[]}; vacio si falla
     */
    public function pricing(array $payload): array
    {
        $ctx = ['endpoint' => self::PRICING_PATH];
        try {
            $raw = $this->send(
                self::PRICING_PATH,
                $payload,
                (string)($payload['domain'] ?? ''),
                $ctx
            );
            return $this->normalizePricing($this->resolve($raw, $ctx), $ctx);
        } catch (\Throwable $e) {
            $this->reporter->report(ErrorCodes::PHP_EXCEPTION, $ctx, $e);
            return ['pickup' => false, 'rates' => [], 'errors' => []];
        }
    }

    /**
     * Siempre intenta parsear el body (el backend devuelve el status HTTP real con el mismo envoltorio).
     *
     * @return array|null {status:int, envelope:?array}; null si no hubo respuesta (ya reportado)
     */
    private function send(string $path, array $payload, string $shop, array &$ctx): ?array
    {
        if (!$this->canCall()) {
            return null;
        }
        $requestId = $this->signer->newRequestId();
        $ctx['requestId'] = $requestId;
        $options = $this->options($path, $payload, $shop, $requestId);
        if ($options === null) {
            return null;
        }
        try {
            $response = $this->http->request('POST', $this->url($path), $options);
        } catch (\Throwable $e) {
            $this->failure($e, $ctx);
            return null;
        }
        $json = json_decode((string)$response->getBody(), true);
        $envelope = is_array($json) && isset($json['success']) ? $json : null;
        return ['status' => (int)$response->getStatusCode(), 'envelope' => $envelope];
    }
    private function canCall(): bool
    {
        if (!$this->signer->isConfigured()) {
            $this->reporter->report(ErrorCodes::CONFIG_MISSING);
            return false;
        }
        $now = microtime(true);
        if ($this->budgetStart === null || ($now - $this->lastCall) > self::BUDGET_IDLE_RESET) {
            $this->budgetStart = $now;
        }
        $this->lastCall = $now;
        if ($this->remaining() < self::MIN_REMAINING) {
            $this->reporter->report(ErrorCodes::HTTP_TIMEOUT, ['detail' => 'time budget exhausted']);
            return false;
        }
        return true;
    }

    private function remaining(): float
    {
        return self::BUDGET - (microtime(true) - (float)$this->budgetStart);
    }

    private function url(string $path): string
    {
        return $this->signer->baseUrl() . $path;
    }

    private function options(string $path, array $payload, string $shop, string $requestId): ?array
    {
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
        if ($body === false) {
            $this->reporter->report(ErrorCodes::PHP_EXCEPTION, [
                'endpoint' => $path,
                'requestId' => $requestId,
                'detail' => 'payload could not be encoded',
            ]);
            return null;
        }
        return [
            'headers' => $this->signer->headers($path, $shop, $requestId),
            'body' => $body,
            'http_errors' => false,
            'connect_timeout' => self::CONNECT_TIMEOUT,
            'timeout' => max(0.5, min(self::TIMEOUT, $this->remaining())),
        ];
    }

    /**
     * @param mixed $reason
     */
    private function failure($reason, array $ctx): ?array
    {
        $throwable = $reason instanceof \Throwable ? $reason : null;
        $message = $throwable !== null ? $throwable->getMessage() : '';
        $isTimeout = $throwable instanceof ConnectException
            || stripos($message, 'timed out') !== false
            || stripos($message, 'cURL error 28') !== false;
        $this->reporter->report(
            $isTimeout ? ErrorCodes::HTTP_TIMEOUT : ErrorCodes::PHP_EXCEPTION,
            $ctx,
            $throwable
        );
        return null;
    }

    /**
     * Respuestas esperadas del checkout (sin telemetria ni logs warning/error).
     */
    private function isExpectedFailure(array $envelope): bool
    {
        return in_array(
            $envelope['errorCode'] ?? null,
            ['MGT_VAL_INCOMPLETE_INPUT', 'MGT_PRC_NO_RATES', 'MGT_GEO_NOT_FOUND', 'MGT_PRC_INVALID_INPUT'],
            true
        );
    }

    /**
     * Clasifica la respuesta: devuelve el envoltorio solo si fue exitosa (2xx y success=true).
     * Esperadas => debug; tecnicas => un evento de telemetria.
     */
    private function resolve(?array $raw, array &$ctx): ?array
    {
        if ($raw === null) {
            return null;
        }
        $status = $raw['status'];
        $envelope = $raw['envelope'];
        $ctx['httpStatus'] = $status;
        if ($envelope === null) {
            $this->reporter->report($status === 200 ? ErrorCodes::BAD_JSON : ErrorCodes::HTTP_STATUS, $ctx);
            return null;
        }
        if (isset($envelope['requestId']) && is_string($envelope['requestId'])) {
            $ctx['requestId'] = $envelope['requestId'];
        }
        $code = isset($envelope['errorCode']) && is_string($envelope['errorCode']) ? $envelope['errorCode'] : '';
        if ($envelope['success'] === true && $status >= 200 && $status < 300) {
            return $envelope;
        }
        if ($envelope['success'] !== true && $this->isExpectedFailure($envelope)) {
            $this->reporter->debug('no coverage or incomplete input', $ctx + ['detail' => $code]);
            return null;
        }
        $this->reporter->report(ErrorCodes::HTTP_STATUS, $ctx + ['detail' => $code !== '' ? 'backend ' . $code : '']);
        return null;
    }
    private function normalizeGeo(?array $envelope, array $ctx): array
    {
        if ($envelope === null) {
            return [];
        }
        $data = $envelope['data'] ?? null;
        if (!is_array($data)
            || !isset($data['districtCode'])
            || !is_scalar($data['districtCode'])
            || (string)$data['districtCode'] === ''
        ) {
            $this->reporter->report(ErrorCodes::MISSING_KEY, $ctx + ['detail' => 'data.districtCode']);
            return [];
        }
        return [
            'districtCode' => (string)$data['districtCode'],
            'regionCode' => isset($data['regionCode']) && is_scalar($data['regionCode'])
                ? (string)$data['regionCode'] : '',
            'pickup' => ($data['pickup'] ?? false) === true,
            'pickupInfo' => isset($data['pickupInfo']) && is_array($data['pickupInfo']) ? $data['pickupInfo'] : [],
        ];
    }

    private function str(array $source, string $key): string
    {
        return isset($source[$key]) && is_scalar($source[$key]) ? (string)$source[$key] : '';
    }

    private function normalizePricing(?array $envelope, array $ctx): array
    {
        $empty = ['pickup' => false, 'rates' => [], 'errors' => []];
        if ($envelope === null) {
            return $empty;
        }

        if (!isset($envelope['rates']) || !is_array($envelope['rates'])) {
            $this->reporter->report(ErrorCodes::MISSING_KEY, $ctx + ['detail' => 'rates']);
            return $empty;
        }
        $rates = [];
        foreach ($envelope['rates'] as $rate) {
            if (!is_array($rate) || !isset($rate['serviceType']) || !is_string($rate['serviceType'])
                || !isset($rate['total']) || !is_numeric($rate['total'])
            ) {
                continue;
            }
            $rates[] = [
                'serviceType' => $rate['serviceType'],
                'methodTitle' => $this->str($rate, 'methodTitle'),
                'carrierTitle' => $this->str($rate, 'carrierTitle'),
                'title' => $this->str($rate, 'title'),
                'promiseDay' => $this->str($rate, 'promiseDay'),
                'total' => (float)$rate['total'],
                'currency' => $this->str($rate, 'currency'),
                'familiaProducto' => $this->str($rate, 'familiaProducto'),
            ];
        }
        $errors = [];
        if (isset($envelope['errors']) && is_array($envelope['errors'])) {
            foreach ($envelope['errors'] as $error) {
                if (is_array($error) && isset($error['serviceType'], $error['errorCode'])
                    && is_string($error['serviceType']) && is_string($error['errorCode'])
                ) {
                    $errors[] = ['serviceType' => $error['serviceType'], 'errorCode' => $error['errorCode']];
                }
            }
        }

        return ['pickup' => ($envelope['pickup'] ?? false) === true, 'rates' => $rates, 'errors' => $errors];
    }
}