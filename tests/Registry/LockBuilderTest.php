<?php

declare(strict_types=1);

namespace MxPackages\Tests\Registry;

use MxPackages\Registry\InstalledState;
use MxPackages\Registry\LockBuilder;
use MxPackages\Tests\Support\FakePackage;
use MxPackages\Tests\Support\Sandbox;
use PHPUnit\Framework\TestCase;

final class LockBuilderTest extends TestCase
{
    /** @var Sandbox */
    private $box;

    protected function setUp(): void
    {
        $this->box = new Sandbox();
        $this->box->modx->objects['transport.modTransportPackage'] = [new FakePackage('foo-1.0.0-pl', '2026-01-01 10:00:00')];
    }

    protected function tearDown(): void
    {
        $this->box->cleanup();
    }

    private function builder(): LockBuilder
    {
        return new LockBuilder($this->box->workspace(), new InstalledState($this->box->modx));
    }

    public function testWithoutApplyNothingIsWritten(): void
    {
        $this->box->archive('foo-1.0.0-pl', 'core/packages');

        $result = $this->builder()->rebuild();

        self::assertFalse($result['written']);
        self::assertSame(['foo'], array_keys($result['entries']));
        self::assertFileDoesNotExist($this->box->lock->path());
        self::assertSame([], $this->box->mirror->put);
    }

    public function testApplyWritesAndKeepsPreviousArchiveInMirror(): void
    {
        $this->box->archive('foo-1.0.0-pl', 'core/packages');
        $this->box->lock->write(['foo' => $this->box->archive('foo-0.9.0-pl')]);

        $result = $this->builder()->rebuild(true);

        self::assertTrue($result['written']);
        self::assertSame('1.0.0-pl', $this->box->lock->read()['foo']['version']);
        self::assertTrue($this->box->mirror->has('foo-0.9.0-pl.transport.zip'));
    }

    public function testChangedBuildNeedsForce(): void
    {
        $previous = $this->box->archive('foo-1.0.0-pl', 'mirror', 'прежняя сборка');
        $this->box->lock->write(['foo' => $previous]);
        $this->box->archive('foo-1.0.0-pl', 'core/packages', 'другая сборка');

        $refused = $this->builder()->rebuild(true);
        self::assertFalse($refused['written']);
        self::assertCount(1, $refused['blocked']);
        self::assertSame($previous['sha256'], $this->box->lock->read()['foo']['sha256']);

        self::assertTrue($this->builder()->rebuild(true, true)['written']);
        self::assertSame(hash('sha256', 'другая сборка'), $this->box->lock->read()['foo']['sha256']);
    }

    public function testMissingPackageNeedsForce(): void
    {
        $this->box->archive('foo-1.0.0-pl', 'core/packages');
        $this->box->lock->write(['bar' => $this->box->archive('bar-1.0.0-pl')]);

        self::assertFalse($this->builder()->rebuild(true)['written']);
        self::assertTrue($this->builder()->rebuild(true, true)['written']);
        self::assertSame(['foo'], array_keys($this->box->lock->read()));
    }

    /** Архива в core/packages/ нет, но запись той же версии верна — она остаётся. */
    public function testEntrySurvivesWhenLocalArchiveIsGone(): void
    {
        $previous = $this->box->archive('foo-1.0.0-pl');
        $this->box->lock->write(['foo' => $previous]);

        $result = $this->builder()->rebuild(true);

        self::assertSame($previous['sha256'], $this->box->lock->read()['foo']['sha256']);
        self::assertCount(1, $result['warnings']);
    }

    /** Два пакета, у foo записана сумма установленного архива. */
    private function twoPackages(string $recorded): void
    {
        $record = ['mxpackages' => ['sha256' => $recorded, 'installed' => '2026-01-01 10:00:00']];
        $this->box->modx->objects['transport.modTransportPackage'] = [
            new FakePackage('foo-1.0.0-pl', '2026-01-01 10:00:00', ['attributes' => $record]),
            new FakePackage('bar-1.0.0-pl', '2026-01-01 10:00:00'),
        ];
        $this->box->archive('foo-1.0.0-pl', 'core/packages');
        $this->box->archive('bar-1.0.0-pl', 'core/packages');
    }

    public function testArchiveOtherThanInstalledIsRefused(): void
    {
        $this->twoPackages(str_repeat('0', 64));

        self::assertCount(1, $this->builder()->rebuild()['refused']);
        $result = $this->builder()->rebuild(true);
        self::assertCount(1, $result['refused']);
        self::assertSame(['bar'], array_keys($this->box->lock->read()));
        self::assertSame(['bar-1.0.0-pl.transport.zip'], $this->box->mirror->put);

        $forced = $this->builder()->rebuild(true, true);
        self::assertSame([], $forced['refused']);
        self::assertEqualsCanonicalizing(['bar', 'foo'], array_keys($this->box->lock->read()));
    }

    public function testRefusedPackageKeepsPreviousEntry(): void
    {
        $this->twoPackages(str_repeat('0', 64));
        $previous = $this->box->archive('foo-1.0.0-pl', 'mirror', 'верная сборка');
        $this->box->lock->write(['foo' => $previous]);

        $this->builder()->rebuild(true);

        self::assertSame($previous['sha256'], $this->box->lock->read()['foo']['sha256']);
        self::assertSame(['bar-1.0.0-pl.transport.zip'], $this->box->mirror->put);
    }

    public function testInterruptedPackageIsNeverRecorded(): void
    {
        $this->twoPackages(hash('sha256', 'архив foo-1.0.0-pl'));
        $this->box->installer->pending()->begin('foo-1.0.0-pl');

        $result = $this->builder()->rebuild(true, true);

        self::assertCount(1, $result['refused']);
        self::assertSame(['bar'], array_keys($this->box->lock->read()));
    }

    public function testPackageWithoutRecordedSumIsAcceptedWithNotice(): void
    {
        $this->box->archive('foo-1.0.0-pl', 'core/packages');

        $result = $this->builder()->rebuild(true);

        self::assertTrue($result['written']);
        self::assertSame([], $result['warnings']);
        self::assertStringContainsString('foo', $result['notices'][0]);
    }

    public function testReadOnlyMirrorLeavesRegistryAlone(): void
    {
        $this->box->archive('foo-1.0.0-pl', 'core/packages');
        $this->box->mirror->readOnly = true;

        $result = $this->builder()->rebuild(true);
        self::assertFalse($result['written']);
        self::assertNotSame([], $result['refused']);
        self::assertFileDoesNotExist($this->box->lock->path());

        $this->box->lock->write(['foo' => $this->box->archive('foo-0.9.0-pl')]);
        self::assertFalse($this->builder()->rebuild(true)['written']);
        self::assertSame('0.9.0-pl', $this->box->lock->read()['foo']['version']);
    }
}
