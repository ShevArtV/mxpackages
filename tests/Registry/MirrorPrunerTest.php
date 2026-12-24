<?php

declare(strict_types=1);

namespace MxPackages\Tests\Registry;

use MxPackages\Mirror\LocalPackageMirror;
use MxPackages\Registry\LockFile;
use MxPackages\Registry\MirrorPruner;
use MxPackages\Tests\Support\Sandbox;
use PHPUnit\Framework\TestCase;

final class MirrorPrunerTest extends TestCase
{
    /** @var Sandbox */
    private $box;

    protected function setUp(): void
    {
        $this->box = new Sandbox();
        foreach (['foo-1.0.0-pl', 'foo-1.1.0-pl', 'foo-1.2.0-pl', 'bar-1.0.0-pl'] as $signature) {
            $this->box->archive($signature);
        }
        $this->box->lock->write(['foo' => $this->box->archive('foo-1.2.0-pl')]);
        (new LockFile($this->box->root . '/other.php'))->write(['foo' => $this->box->archive('foo-1.0.0-pl')]);
    }

    protected function tearDown(): void
    {
        $this->box->cleanup();
    }

    private function prune(int $keep, array $also, bool $apply): array
    {
        $mirror = new LocalPackageMirror($this->box->root . '/mirror');
        $rows = (new MirrorPruner($mirror, $this->box->lock))->prune($keep, $also, $apply);

        return array_column($rows, 'archive');
    }

    public function testArchivesOfBothRegistriesStay(): void
    {
        $removed = $this->prune(0, [$this->box->root . '/other.php'], true);
        sort($removed);

        self::assertSame(['bar-1.0.0-pl.transport.zip', 'foo-1.1.0-pl.transport.zip'], $removed);
        self::assertTrue($this->box->mirror->has('foo-1.0.0-pl.transport.zip'));
        self::assertFalse($this->box->mirror->has('foo-1.1.0-pl.transport.zip'));
    }

    public function testKeepLeavesNewestUnreferencedAndPlanDeletesNothing(): void
    {
        self::assertSame(['foo-1.0.0-pl.transport.zip'], $this->prune(1, [], false));
        self::assertTrue($this->box->mirror->has('foo-1.0.0-pl.transport.zip'));
    }

    public function testUnreadableRegistryStopsEverything(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->prune(0, [$this->box->root . '/nope.php'], true);
    }
}
