<?php

declare(strict_types=1);

namespace MxPackages\Tests\Registry;

use MxPackages\Registry\PackageAdder;
use MxPackages\Tests\Support\FakePackage;
use MxPackages\Tests\Support\FakeProvider;
use MxPackages\Tests\Support\Sandbox;
use MxPackages\Tests\Support\TestServer;
use PHPUnit\Framework\TestCase;

final class PackageAdderTest extends TestCase
{
    /** @var TestServer */
    private static $server;

    /** @var Sandbox */
    private $box;

    public static function setUpBeforeClass(): void
    {
        self::$server = new TestServer();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
    }

    protected function setUp(): void
    {
        $this->box = new Sandbox();
        $this->box->lock->write([]);
        $this->box->modx->objects['transport.modTransportProvider'] = [new FakeProvider(self::$server->base . '/extras/')];
    }

    protected function tearDown(): void
    {
        $this->box->cleanup();
    }

    private function adder(): PackageAdder
    {
        return new PackageAdder($this->box->workspace());
    }

    private function known(string $name, string $signature, string $origin = 'store', string $sha = ''): void
    {
        $entry = $this->box->archive($signature, 'src');
        $this->box->lock->write([$name => ['origin' => $origin, 'sha256' => $sha ?: $entry['sha256'], 'requires' => []] + $entry]);
    }

    private function assertUntouched(): void
    {
        self::assertSame([], $this->box->installer->installed);
        self::assertSame([], $this->box->mirror->put);
    }

    public function testPlanShowsAddressAndSumAndTouchesNothing(): void
    {
        $result = $this->adder()->add('foo', 'store');

        self::assertTrue($result['success'], $result['message']);
        self::assertStringContainsString(self::$server->base . '/extras/dl/foo-1.1.0-pl.transport.zip', $result['message']);
        self::assertStringContainsString(hash('sha256', 'архив foo-1.1.0-pl.transport.zip'), $result['message']);
        self::assertStringNotContainsString('secret', $result['message']);
        $this->assertUntouched();
        self::assertSame([], glob(sys_get_temp_dir() . '/foo-1.1.0-pl*'));
    }

    public function testProviderPackageNeedsConfirmedSum(): void
    {
        $sum = hash('sha256', 'архив foo-1.1.0-pl.transport.zip');

        $refused = $this->adder()->add('foo', 'store', null, null, true);
        self::assertFalse($refused['success']);
        self::assertStringContainsString('--sha256=' . $sum, $refused['message']);
        $wrong = $this->adder()->add('foo', 'store', null, null, true, false, str_repeat('a', 64));
        self::assertFalse($wrong['success']);
        $this->assertUntouched();

        $done = $this->adder()->add('foo', 'store', null, null, true, false, $sum);
        self::assertTrue($done['success'], $done['message']);
        self::assertSame($sum, $this->box->installer->sums['foo-1.1.0-pl']);
        self::assertSame($sum, $this->box->lock->read()['foo']['sha256']);
    }

    public function testConfirmationCanBeSwitchedOff(): void
    {
        $result = (new PackageAdder($this->box->workspace(), false))->add('foo', 'store', null, null, true);

        self::assertTrue($result['success'], $result['message']);
    }

    public function testUpdateCannotChangeIdentifier(): void
    {
        $this->known('foo', 'foo-1.0.0-pl', 'file');
        $this->box->archive('foobar-2.0.0-pl', 'src');
        $file = $this->box->root . '/src/foobar-2.0.0-pl.transport.zip';

        $result = $this->adder()->add('foo', null, null, $file, true);

        self::assertFalse($result['success']);
        self::assertStringContainsString('foobar', $result['message']);
        $this->assertUntouched();
    }

    public function testDisplayNameKeepsItsIdentifier(): void
    {
        $this->known('Rich Editor', 'richeditor-1.0.0-pl');

        self::assertSame('2.0.0-pl', $this->adder()->add('Rich Editor')['version']);
        self::assertSame(
            [['package' => 'Rich Editor', 'current' => '1.0.0-pl', 'available' => '2.0.0-pl']],
            $this->adder()->checkUpdates()
        );
    }

    public function testRebuiltArchiveOfSameVersionNeedsForce(): void
    {
        $this->known('foo', 'foo-1.0.0-pl', 'file', str_repeat('b', 64));
        $file = $this->box->root . '/src/foo-1.0.0-pl.transport.zip';

        self::assertFalse($this->adder()->add('foo', null, null, $file, true)['success']);
        $this->assertUntouched();
        self::assertTrue($this->adder()->add('foo', null, null, $file, true, true)['success']);
    }

    public function testFailedInstallLeavesRegistryUntouched(): void
    {
        $this->known('foo', 'foo-1.0.0-pl', 'file');
        $before = $this->box->lock->read();
        $this->box->archive('foo-1.2.0-pl', 'src');
        $this->box->installer->failWhen = static function (): string {
            return 'сбой';
        };

        $result = $this->adder()->add('foo', null, null, $this->box->root . '/src/foo-1.2.0-pl.transport.zip', true);

        self::assertFalse($result['success']);
        self::assertSame($before, $this->box->lock->read());
    }

    public function testBadFileNameIsRefused(): void
    {
        file_put_contents($this->box->root . '/src/evil.transport.zip', 'x');

        self::assertFalse($this->adder()->add('evil', 'file', null, $this->box->root . '/src/evil.transport.zip', true)['success']);
        self::assertFalse($this->adder()->add("O'Brien */", 'file', null, 'x', true)['success']);
        $this->assertUntouched();
    }

    public function testNameIsTakenFromDatabase(): void
    {
        $this->box->archive('foo-1.0.0-pl', 'src');
        $this->box->modx->objects['transport.modTransportPackage'] = [new FakePackage('foo-1.0.0-pl', null, [
            'package_name' => 'Foo',
            'attributes' => ['requires' => ['php' => '>=7.4', 'pdotools' => '*']],
        ])];

        $result = $this->adder()->add('foo', 'file', null, $this->box->root . '/src/foo-1.0.0-pl.transport.zip', true);

        self::assertTrue($result['success'], $result['message']);
        self::assertSame(['pdotools'], $this->box->lock->read()['Foo']['requires']);
    }

    private function addFile(string $signature, bool $force = false): array
    {
        $file = $this->box->root . '/src/' . $signature . '.transport.zip';

        return $this->adder()->add('foo', 'file', null, $file, true, $force);
    }

    public function testFailedArchiveDoesNotStayInMirror(): void
    {
        $this->box->archive('foo-1.0.0-pl', 'src');
        $this->box->installer->failWhen = static function (): string {
            return 'сбой';
        };

        self::assertFalse($this->addFile('foo-1.0.0-pl')['success']);
        self::assertFalse($this->box->mirror->has('foo-1.0.0-pl.transport.zip'));
        self::assertSame([], $this->box->lock->read());
    }

    public function testArchiveOverwrittenByFailedAddIsReturned(): void
    {
        $previous = $this->box->archive('foo-1.0.0-pl', 'mirror', 'прежняя сборка');
        $this->box->archive('foo-1.0.0-pl', 'src', 'новая сборка');
        $this->box->installer->failWhen = static function (): string {
            return 'сбой';
        };

        self::assertFalse($this->addFile('foo-1.0.0-pl', true)['success']);
        self::assertSame($previous['sha256'], hash_file('sha256', $this->box->root . '/mirror/' . $previous['archive']));
    }

    public function testInstalledBuildIsNotReplacedWithoutForce(): void
    {
        $this->box->archive('foo-1.0.0-pl', 'src', 'другая сборка');
        $this->box->installer->versions = ['foo' => '1.0.0-pl'];
        $this->box->installer->installedSums = ['foo' => str_repeat('0', 64)];

        $refused = $this->addFile('foo-1.0.0-pl');
        self::assertFalse($refused['success']);
        self::assertStringContainsString('--force', $refused['message']);
        $this->assertUntouched();
        self::assertTrue($this->addFile('foo-1.0.0-pl', true)['success']);
    }
}
