<?php

declare(strict_types=1);

namespace MxPackages\Tests\Registry;

use MxPackages\Http\Downloader;
use MxPackages\Registry\ProviderSync;
use MxPackages\Tests\Support\FakeProvider;
use PHPUnit\Framework\TestCase;

final class ProviderSyncTest extends TestCase
{
    /** @var string */
    private $file;

    /** @var FakeProvider */
    private $provider;

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    private function sync(string $url): array
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'mxp');
        file_put_contents($this->file, '<?php return ' . var_export([['name' => 'shop', 'service_url' => $url]], true) . ';');
        $this->provider = new FakeProvider('https://old.example/extras/', 'shop');
        $this->provider->fields['api_key'] = 'key';
        $this->provider->fields['active'] = 1;
        $modx = new \modX();
        $modx->objects['transport.modTransportProvider'] = [$this->provider];

        return (new ProviderSync($modx, $this->file, new Downloader()))->sync(true)[0];
    }

    public function testKeyDoesNotFollowProviderToAnotherHost(): void
    {
        $row = $this->sync('https://new.example/extras/');

        self::assertSame('', $this->provider->fields['api_key']);
        self::assertStringContainsString('api_key', $row['note']);
    }

    public function testKeyStaysOnSameHost(): void
    {
        $this->sync('https://old.example/other/');

        self::assertSame('key', $this->provider->fields['api_key']);
        self::assertSame('https://old.example/other/', $this->provider->fields['service_url']);
    }

    public function testPlainHttpIsRefused(): void
    {
        self::assertSame('error', $this->sync('http://old.example/extras/')['action']);
        self::assertSame('https://old.example/extras/', $this->provider->fields['service_url']);
    }
}
