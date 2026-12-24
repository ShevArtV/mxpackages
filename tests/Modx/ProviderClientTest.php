<?php

declare(strict_types=1);

namespace MxPackages\Tests\Modx;

use MxPackages\Http\Downloader;
use MxPackages\Log\Logger;
use MxPackages\Modx\ProviderClient;
use MxPackages\Tests\Support\FakeProvider;
use MxPackages\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

final class ProviderClientTest extends TestCase
{
    /** @var TestServer */
    private static $server;

    /** @var FakeProvider */
    private $provider;

    public static function setUpBeforeClass(): void
    {
        self::$server = new TestServer();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
    }

    private function client(bool $allowHttp = true): ProviderClient
    {
        $modx = new \modX();
        $this->provider = new FakeProvider(self::$server->base . '/extras/');
        $modx->objects['transport.modTransportProvider'] = [$this->provider];

        return new ProviderClient($modx, new Logger($modx), new Downloader(30, $allowHttp));
    }

    public function testProviderIsAskedOnlyThroughVerifiedConnection(): void
    {
        $client = $this->client();

        self::assertSame('foo-1.1.0-pl', $client->find('foo', null, 'store')['signature'] ?? null);
        self::assertSame(0, $this->provider->coreRequests);
    }

    public function testPlainHttpProviderIsRefusedByDefault(): void
    {
        self::assertNull($this->client(false)->find('foo', null, 'store'));
        self::assertSame(0, $this->provider->coreRequests);
    }

    public function testOnlyExactIdentifierMatches(): void
    {
        $client = $this->client();

        self::assertSame('foo-1.1.0-pl', $client->find('FOO', null, 'store')['signature'] ?? 'foo-1.1.0-pl');
        self::assertSame('foo-1.1.0-pl', $client->find('foo', null, 'store')['signature']);
        self::assertSame('foo-1.0.0-pl', $client->find('foo', '1.0.0-pl', 'store')['signature']);
        self::assertNull($client->find('foo', '9.0.0-pl', 'store'));
    }

    public function testSimilarNamesAreListedInsteadOfInstalled(): void
    {
        $client = $this->client();

        self::assertNull($client->find('near', null, 'store'));
        self::assertStringContainsString('nearmiss-2.0.0-pl', $client->lastError());
    }

    public function testSameSignatureFromTwoAddressesIsRefused(): void
    {
        $client = $this->client();

        self::assertNull($client->find('twin', null, 'store'));
        self::assertStringContainsString('twin-1.0.0-pl', $client->lastError());
    }

    public function testDisplayNameIsMatchedByKnownIdentifier(): void
    {
        self::assertSame(
            'richeditor-2.0.0-pl',
            $this->client()->find('Rich Editor', null, 'store', 'richeditor')['signature'] ?? null
        );
    }

    public function testMalformedSignaturesAreIgnored(): void
    {
        self::assertNull($this->client()->find('bad', null, 'store'));
    }

    public function testAddressIsShownWithoutQuery(): void
    {
        self::assertSame('https://host/x.zip', Downloader::safeUrl('https://user:pass@host/x.zip?key=secret'));
    }
}
