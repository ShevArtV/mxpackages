<?php

declare(strict_types=1);

namespace MxPackages\Tests\Registry;

use MxPackages\Registry\InstalledState;
use MxPackages\Registry\Pruner;
use MxPackages\Tests\Support\FakePackage;
use MxPackages\Tests\Support\Sandbox;
use PHPUnit\Framework\TestCase;

final class PrunerTest extends TestCase
{
    /** @var Sandbox */
    private $box;

    protected function setUp(): void
    {
        $this->box = new Sandbox();
        $this->box->lock->write([]);
    }

    protected function tearDown(): void
    {
        $this->box->cleanup();
    }

    private function prune(int $keep, bool $apply = true): array
    {
        $rows = (new Pruner($this->box->workspace(), new InstalledState($this->box->modx)))->prune($keep, $apply);

        return array_column($rows, 'signature');
    }

    private function files(string ...$signatures): void
    {
        foreach ($signatures as $signature) {
            $this->box->archive($signature, 'core/packages');
        }
    }

    private function left(): array
    {
        return array_map('basename', glob($this->box->root . '/core/packages/*.transport.zip'));
    }

    public function testInstalledVersionStays(): void
    {
        $this->files('foo-1.0.0-pl', 'foo-1.1.0-pl', 'foo-1.2.0-pl');
        $this->box->modx->objects['transport.modTransportPackage'] = [new FakePackage('foo-1.0.0-pl', '2026-01-01 10:00:00')];

        self::assertSame(['foo-1.1.0-pl'], $this->prune(0));
        self::assertSame(['foo-1.0.0-pl.transport.zip', 'foo-1.2.0-pl.transport.zip'], $this->left());
    }

    public function testLockedVersionStaysAndPlanDeletesNothing(): void
    {
        $this->files('foo-1.0.0-pl', 'foo-1.1.0-pl', 'foo-1.2.0-pl');
        $this->box->lock->write(['foo' => $this->box->archive('foo-1.1.0-pl')]);

        self::assertSame(['foo-1.0.0-pl'], $this->prune(0, false));
        self::assertCount(3, $this->left());
    }

    public function testCoreAndForeignFilesAreNotTouched(): void
    {
        $this->files('core', 'core-1.0.0-pl', 'core-2.0.0-pl', 'my-pack-1.0.0-pl', 'my-other-1.0.0-pl');

        self::assertSame([], $this->prune(0));
        self::assertCount(5, $this->left());
    }

    public function testNegativeKeepIsRefused(): void
    {
        $this->files('foo-1.0.0-pl');
        $this->expectException(\InvalidArgumentException::class);
        $this->prune(-1);
    }
}
