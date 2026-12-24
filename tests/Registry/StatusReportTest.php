<?php

declare(strict_types=1);

namespace MxPackages\Tests\Registry;

use MxPackages\Registry\InstalledState;
use MxPackages\Registry\StatusReport;
use MxPackages\Tests\Support\FakePackage;
use MxPackages\Tests\Support\Sandbox;
use PHPUnit\Framework\TestCase;

final class StatusReportTest extends TestCase
{
    /** @var Sandbox */
    private $box;

    protected function setUp(): void
    {
        $this->box = new Sandbox();
        $this->box->lock->write(['foo' => $this->box->archive('foo-1.0.0-pl')]);
    }

    protected function tearDown(): void
    {
        $this->box->cleanup();
    }

    private function row(array $attributes = []): array
    {
        $this->box->modx->objects['transport.modTransportPackage'] = [
            new FakePackage('foo-1.0.0-pl', '2026-01-01 10:00:00', ['attributes' => $attributes]),
        ];

        return (new StatusReport($this->box->workspace(), new InstalledState($this->box->modx)))->status()[0];
    }

    public function testSameVersionFromAnotherArchiveIsReported(): void
    {
        $record = ['mxpackages' => ['sha256' => str_repeat('0', 64), 'installed' => '2026-01-01 10:00:00']];

        self::assertSame('content', $this->row($record)['verdict']);
    }

    public function testWithoutRecordArchiveOnDiskIsCompared(): void
    {
        $this->box->archive('foo-1.0.0-pl', 'core/packages', 'другая сборка');
        self::assertSame('content', $this->row()['verdict']);

        $this->box->archive('foo-1.0.0-pl', 'core/packages');
        self::assertSame('ok', $this->row()['verdict']);
    }

    public function testUnknownContentIsOkWithNote(): void
    {
        self::assertSame('ok', $this->row()['verdict']);
        self::assertNotSame('', $this->row()['note']);
    }

    public function testInterruptedInstallationIsReported(): void
    {
        $record = ['mxpackages' => ['sha256' => $this->box->lock->read()['foo']['sha256'], 'installed' => '2026-01-01 10:00:00']];
        self::assertSame('ok', $this->row($record)['verdict']);

        $this->box->installer->pending()->begin('foo-2.0.0-pl');
        $this->box->installer->pending()->begin('bar-1.0.0-pl');
        self::assertSame('interrupted', $this->row($record)['verdict']);

        $rows = (new StatusReport($this->box->workspace(), new InstalledState($this->box->modx)))->status();
        self::assertSame(['foo', 'bar'], array_column($rows, 'package'));
        self::assertSame('interrupted', $rows[1]['verdict']);
    }

    public function testInterruptedPackageOutsideRegistryIsReportedOnce(): void
    {
        $this->box->modx->objects['transport.modTransportPackage'] = [new FakePackage('bar-1.0.0-pl', '2026-01-01 10:00:00')];
        $this->box->installer->pending()->begin('bar-1.0.0-pl');

        $rows = (new StatusReport($this->box->workspace(), new InstalledState($this->box->modx)))->status();
        self::assertSame(['missing', 'interrupted'], array_column($rows, 'verdict'));
    }
}
