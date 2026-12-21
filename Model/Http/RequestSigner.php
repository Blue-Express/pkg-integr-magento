<?php declare(strict_types=1);

namespace BlueExpress\Shipping\Model\Http;

use BlueExpress\Shipping\Model\BuildConfig;
use Magento\Framework\App\ProductMetadataInterface;

/**
 * Credenciales de build y headers comunes.
 */
class RequestSigner
{
    const PLACEHOLDER = 'PON_AQUI';

    /** @var ProductMetadataInterface */
    private $productMetadata;

    /** @var array */
    private $config;

    public function __construct(ProductMetadataInterface $productMetadata, array $config = [])
    {
        $this->productMetadata = $productMetadata;
        $this->config = $config + [
            'url' => BuildConfig::ORCHESTRATOR_URL,
            'apiKey' => BuildConfig::API_KEY,
            'env' => BuildConfig::ENV,
            'version' => self::composerVersion(),
        ];
    }

    /** Fuente unica de la version: composer.json del modulo (viaja dentro del zip). */
    private static function composerVersion(): string
    {
        $data = json_decode((string)@file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true);
        return is_array($data) ? (string)($data['version'] ?? '') : '';
    }

    public function isConfigured(): bool
    {
        foreach (['url', 'apiKey'] as $key) {
            $value = (string)$this->config[$key];
            if ($value === '' || strpos($value, self::PLACEHOLDER) !== false) {
                return false;
            }
        }
        return true;
    }

    public function baseUrl(): string
    {
        return rtrim((string)$this->config['url'], '/');
    }

    public function env(): string
    {
        return (string)$this->config['env'];
    }

    public function pluginVersion(): string
    {
        return (string)$this->config['version'];
    }

    public function magentoVersion(): string
    {
        try {
            return (string)$this->productMetadata->getVersion();
        } catch (\Throwable $e) {
            return '';
        }
    }

    public function newRequestId(): string
    {
        try {
            return bin2hex(random_bytes(16));
        } catch (\Throwable $e) {
            return md5(uniqid('', true));
        }
    }

    /**
     * @param string $path Ruta sin base path, p.ej. /v1/pricing
     */
    public function headers(string $path, string $shop,     string $requestId): array
    {
            return [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'x-api-key' => (string)$this->config['apiKey'],
            'x-shop' => $shop,
            'x-plugin-version' => $this->pluginVersion(),
            'x-magento-version' => $this->magentoVersion(),
            'x-php-version' => PHP_VERSION,
            'x-request-id' => $requestId,
        ];
    }
}
