<?php

declare(strict_types=1);

namespace MxPackages\Tests\Registry;

use MxPackages\Registry\MirrorSync;
use MxPackages\Tests\Support\Sandbox;
use PHPUnit\Framework\TestCase;

final class MirrorSyncTest extends TestCase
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

    public function testArchiveFromCorePackagesIsPublished(): void
    {
        $this->box->lock->write(['Ace' => $this->box->archive('ace-1.9.0-pl', 'core/packages')]);

        $rows = (new MirrorSync($this->box->workspace()))->publish();

        self::assertSame('залит', $rows[0]['action'], $rows[0]['message']);
        self::assertSame(['ace-1.9.0-pl.transport.zip'], $this->box->mirror->published);
    }

    public function testMissingArchiveIsReportedInsteadOfPublished(): void
    {
        $entry = $this->box->archive('ace-1.9.0-pl', 'src');
        $this->box->lock->write(['Ace' => $entry]);

        $rows = (new MirrorSync($this->box->workspace()))->publish();

        self::assertSame('error', $rows[0]['action']);
        self::assertStringContainsString('ни локально, ни в зеркале', $rows[0]['message']);
        self::assertSame([], $this->box->mirror->published);
    }

    public function testLocalCopyWithWrongChecksumIsNotUsed(): void
    {
        $entry = $this->box->archive('ace-1.9.0-pl', 'src');
        file_put_contents($this->box->root . '/core/packages/' . $entry['archive'], 'подмена');
        $this->box->lock->write(['Ace' => $entry]);

        $rows = (new MirrorSync($this->box->workspace()))->publish();

        self::assertSame('error', $rows[0]['action']);
        self::assertSame([], $this->box->mirror->published);
    }

    public function testEntryWithoutChecksumIsAnError(): void
    {
        $this->box->lock->write(['Ace' => ['version' => '1.9.0-pl', 'archive' => '', 'sha256' => '']]);

        $rows = (new MirrorSync($this->box->workspace()))->publish(true);

        self::assertSame('error', $rows[0]['action']);
        self::assertStringContainsString('нет имени архива', $rows[0]['message']);
    }

    public function testWarmSkipsArchivesAlreadyInCache(): void
    {
        $this->box->lock->write(['Ace' => $this->box->archive('ace-1.9.0-pl')]);

        $rows = (new MirrorSync($this->box->workspace()))->warm();

        self::assertSame('ok', $rows[0]['action']);
        self::assertSame([], $this->box->mirror->fetched);
    }
}
