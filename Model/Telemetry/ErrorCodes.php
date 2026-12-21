<?php declare(strict_types=1);

namespace BlueExpress\Shipping\Model\Telemetry;

class ErrorCodes
{
    const HTTP_TIMEOUT = 'BXM_HTTP_TIMEOUT';
    const HTTP_STATUS = 'BXM_HTTP_STATUS';
    const BAD_JSON = 'BXM_BAD_JSON';
    const MISSING_KEY = 'BXM_MISSING_KEY';
    const CONFIG_MISSING = 'BXM_CONFIG_MISSING';
    const PHP_EXCEPTION = 'BXM_PHP_EXCEPTION';
    const ORDER_WEBHOOK_FAILED = 'BXM_ORDER_WEBHOOK_FAILED';

    /** @var array<string,string> */
    private static $messages = [
        self::HTTP_TIMEOUT => 'Orchestrator request timed out or could not connect',
        self::HTTP_STATUS => 'Orchestrator responded with an unexpected HTTP status',
        self::BAD_JSON => 'Orchestrator response is not a valid JSON envelope',
        self::MISSING_KEY => 'Orchestrator response is missing expected keys',
        self::CONFIG_MISSING => 'Orchestrator URL or credentials are not configured in BuildConfig',
        self::PHP_EXCEPTION => 'Unexpected PHP exception in the plugin',
        self::ORDER_WEBHOOK_FAILED => 'Order webhook delivery failed',
    ];

    public static function message(string $code): string
    {
        return self::$messages[$code] ?? $code;
    }

    /**
     * Solo se reportan fallas tecnicas; la ausencia de cobertura o los datos
     * incompletos del checkout son normales y no pasan por aqui.
     */
    public static function level(string $code): string
    {
        return 'error';
    }
}