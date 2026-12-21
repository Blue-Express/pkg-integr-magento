<?php

namespace BlueExpress\Shipping\Tests;

use BlueExpress\Shipping\Model\Http\RequestSigner;
use BlueExpress\Shipping\Tests\Support\FakeMetadata;
use PHPUnit\Framework\TestCase;

class RequestSignerTest extends TestCase
{
    private function signer(array $config = []): RequestSigner
    {
        return new RequestSigner(new FakeMetadata(), $config + ['apiKey' => 'gateway-key', 'url' => 'https://o.test']);
    }

    public function testHeadersCarryIdentity(): void
    {
        $headers = $this->signer()->headers('/v1/geo', 'https://shop.test/', 'rid');
        $this->assertSame('gateway-key', $headers['x-api-key']);
        $this->assertSame('rid', $headers['x-request-id']);
        $this->assertSame('2.4.7', $headers['x-magento-version']);
        $this->assertArrayNotHasKey('apikey', $headers);
        $this->assertArrayNotHasKey('x-bx-signature', $headers);
        $this->assertArrayNotHasKey('x-bx-timestamp', $headers);
    }

    public function testPluginVersionComesFromComposerJson(): void
    {
        $expected = json_decode((string)file_get_contents(dirname(__DIR__) . '/composer.json'), true)['version'];
        $signer = new RequestSigner(new FakeMetadata(), ['apiKey' => 'k', 'url' => 'https://o.test']);
        $this->assertSame($expected, $signer->pluginVersion());
        $this->assertNotSame('', $signer->pluginVersion());
    }

    public function testPlaceholdersAreNotConfigured(): void
    {
        $this->assertTrue($this->signer()->isConfigured());
        $this->assertFalse($this->signer(['url' => 'PON_AQUI_LA_URL'])->isConfigured());
        $this->assertFalse($this->signer(['apiKey' => 'PON_AQUI_API_KEY'])->isConfigured());
        $this->assertFalse($this->signer(['apiKey' => ''])->isConfigured());
    }
}
