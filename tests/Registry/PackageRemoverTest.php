<?php

declare(strict_types=1);

namespace MxPackages\Tests\Registry;

use MxPackages\Registry\PackageRemover;
use MxPackages\Tests\Support\Sandbox;
use PHPUnit\Framework\TestCase;

final class PackageRemoverTest extends TestCase
{
    /** @var Sandbox */
    private $box;

    /** @var array<string, string> */
    private $written = [];

    protected function setUp(): void
    {
        $this->box = new Sandbox(['ace' => '1.9.0-pl']);
        $this->box->lock->write([
            'Ace' => $this->box->archive('ace-1.9.0-pl'),
            'pdoTools' => $this->box->archive('pdotools-3.0.2-pl'),
        ]);
    }

    protected function tearDown(): void
    {
        $this->box->cleanup();
    }

    private function remover(?string $migrationsDir = '/srv/site/core/migrations'): PackageRemover
    {
        return new PackageRemover($this->box->workspace(), $migrationsDir, '/srv/site/public/', 1, function (string $slug, string $body): string {
            $this->written[$slug] = $body;

            return "/srv/site/core/migrations/20261005_{$slug}.php";
        });
    }

    public function testRelativePath(): void
    {
        self::assertSame('../../public/', PackageRemover::relativePath('/srv/site/core/migrations', '/srv/site/public/'));
        self::assertSame('', PackageRemover::relativePath('/srv/site', '/srv/site/'));
    }

    public function testMigrationBodyIsValidPhp(): void
    {
        $file = $this->box->root . '/src/migration.php';
        file_put_contents($file, $this->remover()->migrationBody("O'Brien"));

        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $output, $code);

        self::assertSame(0, $code, implode("\n", $output));
        self::assertStringContainsString("'/../../public/config.core.php'", (string) file_get_contents($file));
        self::assertStringContainsString('MODX_API_MODE', (string) file_get_contents($file));
    }

    public function testWithoutApplyOnlyPlanIsShown(): void
    {
        $result = $this->remover()->remove('ace');

        self::assertTrue($result['success'], $result['message']);
        self::assertSame([], $this->written);
        self::assertCount(2, $this->box->lock->read());
        self::assertSame([], $this->box->installer->uninstalled);
    }

    public function testApplyWritesMigrationDropsEntryAndUninstallsButKeepsMirror(): void
    {
        $result = $this->remover()->remove('ace', true);

        self::assertTrue($result['success'], $result['message']);
        self::assertSame('20261005_uninstall_ace.php', $result['migration']);
        self::assertArrayHasKey('uninstall_ace', $this->written);
        self::assertSame(['pdoTools'], array_keys($this->box->lock->read()));
        self::assertSame(['Ace'], $this->box->installer->uninstalled);
        self::assertTrue($this->box->mirror->has('ace-1.9.0-pl.transport.zip'));
    }

    public function testWithoutMigrationsNothingChanges(): void
    {
        $result = $this->remover(null)->remove('Ace');

        self::assertFalse($result['success']);
        self::assertCount(2, $this->box->lock->read());
    }

    public function testUnknownPackageIsRefused(): void
    {
        $result = $this->remover()->remove('Nope');

        self::assertFalse($result['success']);
        self::assertSame([], $this->written);
    }
}
