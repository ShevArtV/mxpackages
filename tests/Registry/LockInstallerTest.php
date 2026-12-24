<?php

declare(strict_types=1);

namespace MxPackages\Tests\Registry;

use MxPackages\Registry\LockInstaller;
use MxPackages\Tests\Support\Sandbox;
use PHPUnit\Framework\TestCase;

final class LockInstallerTest extends TestCase
{
    /** @var Sandbox */
    private $box;

    protected function setUp(): void
    {
        $this->box = new Sandbox();
    }

    protected function tearDown(): void
    {
        $this->box->cleanup();
    }

    public function testMissingPackagesAreInstalledAndPresentOnesSkipped(): void
    {
        $this->box->lock->write([
            'Ace' => $this->box->archive('ace-1.9.0-pl'),
            'pdoTools' => $this->box->archive('pdotools-3.0.2-pl'),
        ]);
        $this->box->installer->versions = ['pdotools' => '3.0.2-pl'];

        $rows = (new LockInstaller($this->box->workspace()))->install();

        self::assertSame(['ace-1.9.0-pl'], $this->box->installer->installed);
        self::assertSame(['install', 'skip'], array_column($rows, 'action'));
    }

    public function testDryRunInstallsNothing(): void
    {
        $this->box->lock->write(['Ace' => $this->box->archive('ace-1.9.0-pl')]);

        $rows = (new LockInstaller($this->box->workspace()))->install(true);

        self::assertSame([], $this->box->installer->installed);
        self::assertSame([], $this->box->mirror->fetched);
        self::assertSame('install', $rows[0]['action']);
    }

    public function testNewerInstalledVersionIsKeptUnlessDowngradeAsked(): void
    {
        $this->box->lock->write(['Ace' => $this->box->archive('ace-1.8.0-pl')]);
        $this->box->installer->versions = ['ace' => '1.9.0-pl'];
        $installer = new LockInstaller($this->box->workspace());

        self::assertSame('skip', $installer->install()[0]['action']);
        self::assertSame('downgrade', $installer->install(false, true)[0]['action']);
        self::assertSame(['ace-1.8.0-pl'], $this->box->installer->installed);
    }

    public function testFailedInstallIsRetriedAfterAnotherSucceeds(): void
    {
        // Зависимость не объявлена: msAltCart падает, пока не встанет miniShop2.
        $this->box->lock->write([
            'msAltCart' => $this->box->archive('msaltcart-1.0.0-pl'),
            'miniShop2' => $this->box->archive('minishop2-4.0.0-pl'),
        ]);
        $this->box->installer->failWhen = static function (string $signature, $self): ?string {
            return strpos($signature, 'msaltcart') === 0 && !isset($self->versions['minishop2']) ? 'нет miniShop2' : null;
        };

        $rows = (new LockInstaller($this->box->workspace()))->install();

        self::assertSame(['minishop2-4.0.0-pl', 'msaltcart-1.0.0-pl'], $this->box->installer->installed);
        self::assertNotContains('error', array_column($rows, 'action'));
    }

    public function testMissingArchiveIsReportedByName(): void
    {
        $entry = $this->box->archive('ace-1.9.0-pl');
        unlink($this->box->root . '/mirror/' . $entry['archive']);
        $this->box->lock->write(['Ace' => $entry]);

        $rows = (new LockInstaller($this->box->workspace()))->install();

        self::assertSame('error', $rows[0]['action']);
        self::assertStringContainsString('архива ace-1.9.0-pl.transport.zip нет в зеркале', $rows[0]['message']);
    }

    public function testReinstallPutsPackageAgainEvenIfVersionPresent(): void
    {
        $this->box->lock->write(['Ace' => $this->box->archive('ace-1.9.0-pl')]);
        $this->box->installer->versions = ['ace' => '1.9.0-pl'];

        $result = (new LockInstaller($this->box->workspace()))->reinstall('ace');

        self::assertTrue($result['success'], $result['message']);
        self::assertSame(['ace-1.9.0-pl'], $this->box->installer->installed);
    }

    public function testReinstallDryRunTouchesNothing(): void
    {
        $this->box->lock->write(['Ace' => $this->box->archive('ace-1.9.0-pl')]);

        $result = (new LockInstaller($this->box->workspace()))->reinstall('Ace', true);

        self::assertTrue($result['success']);
        self::assertStringContainsString('в базе не значится', $result['message']);
        self::assertSame([], $this->box->mirror->fetched);
    }

    public function testReinstallRefusesUnknownPackage(): void
    {
        $this->box->lock->write([]);

        $result = (new LockInstaller($this->box->workspace()))->reinstall('Ace');

        self::assertFalse($result['success']);
        self::assertStringContainsString('нет в реестре', $result['message']);
    }

    public function testReinstallRefusesChecksumMismatch(): void
    {
        $entry = $this->box->archive('ace-1.9.0-pl');
        file_put_contents($this->box->root . '/mirror/' . $entry['archive'], 'подмена');
        $this->box->lock->write(['Ace' => $entry]);

        $result = (new LockInstaller($this->box->workspace()))->reinstall('Ace');

        self::assertFalse($result['success']);
        self::assertStringContainsString('sha256 не совпал', $result['message']);
        self::assertSame([], $this->box->installer->installed);
    }

    public function testProviderFromOriginIsPassedToInstaller(): void
    {
        $provider = new class {
            public function get($field)
            {
                return ['id' => 3, 'name' => 'modstore.pro'][$field] ?? null;
            }
        };
        $this->box->modx->objects['transport.modTransportProvider'] = [$provider];
        $this->box->lock->write([
            'ms_CDEK2' => ['origin' => 'modstore.pro'] + $this->box->archive('ms_cdek2-2.15.1-pl'),
            'Ace' => $this->box->archive('ace-1.9.0-pl'),
        ]);

        (new LockInstaller($this->box->workspace()))->install();

        // шифрованный пакет modstore берёт ключ у провайдера записи — scanlocal ставит 0
        self::assertSame(3, $this->box->installer->providers['ms_cdek2-2.15.1-pl']);
        self::assertSame(0, $this->box->installer->providers['ace-1.9.0-pl']);
    }

    public function testAnotherBuildOfSameVersionIsInstalledAgain(): void
    {
        $this->box->lock->write(['Ace' => $this->box->archive('ace-1.9.0-pl')]);
        $this->box->installer->versions['ace'] = '1.9.0-pl';
        $this->box->installer->installedSums['ace'] = str_repeat('0', 64);

        $rows = (new LockInstaller($this->box->workspace()))->install();

        self::assertSame('rebuild', $rows[0]['action']);
        self::assertSame(['ace-1.9.0-pl'], $this->box->installer->installed);
    }

    public function testUnknownBuildIsLeftAlone(): void
    {
        $this->box->lock->write(['Ace' => $this->box->archive('ace-1.9.0-pl')]);
        $this->box->installer->versions['ace'] = '1.9.0-pl';

        self::assertSame('skip', (new LockInstaller($this->box->workspace()))->install()[0]['action']);
    }

    /** @dataProvider installedVersions */
    public function testInterruptedInstallationIsRepaired(string $installed, bool $downgrade): void
    {
        $this->box->lock->write(['Ace' => $this->box->archive('ace-1.8.0-pl')]);
        $this->box->installer->versions = ['ace' => $installed];
        $this->box->installer->pending()->begin('ace-1.9.0-pl');
        $installer = new LockInstaller($this->box->workspace());

        self::assertSame('repair', $installer->install(true, $downgrade)[0]['action']);
        self::assertSame([], $this->box->installer->installed);
        self::assertSame('repair', $installer->install(false, $downgrade)[0]['action']);
        self::assertSame(['ace-1.8.0-pl'], $this->box->installer->installed);
    }

    public function installedVersions(): array
    {
        return [['1.8.0-pl', false], ['1.8.0-pl', true], ['1.9.0-pl', false], ['1.9.0-pl', true]];
    }

    public function testDamagedMarkFileIsAnError(): void
    {
        $this->box->lock->write(['Ace' => $this->box->archive('ace-1.8.0-pl')]);
        file_put_contents($this->box->installer->pending()->path(), 'обрывок');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('.mxpackages.pending.php');
        (new LockInstaller($this->box->workspace()))->install(true);
    }
}
