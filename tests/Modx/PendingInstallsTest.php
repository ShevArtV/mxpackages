<?php

declare(strict_types=1);

namespace MxPackages\Tests\Modx;

use MxPackages\Modx\PendingInstalls;
use PHPUnit\Framework\TestCase;

final class PendingInstallsTest extends TestCase
{
    /** @var string */
    private $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mxp-pending-' . bin2hex(random_bytes(4)) . '/';
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testMarksOfDifferentPackagesAreIndependent(): void
    {
        $pending = new PendingInstalls($this->dir);
        self::assertSame([], $pending->all());

        self::assertNull($pending->begin('Foo-1.0.0-pl'));
        self::assertNull($pending->begin('bar-2.0.0-pl'));
        self::assertSame('Foo-1.0.0-pl', $pending->begin('foo-1.1.0-pl'));
        self::assertSame('foo-1.1.0-pl', $pending->of('FOO'));

        $pending->finish('foo-1.1.0-pl');
        self::assertSame(['bar' => 'bar-2.0.0-pl'], $pending->all());
        $pending->finish('bar-2.0.0-pl');
        self::assertFileDoesNotExist($pending->path());
    }

    public function testFileShowsNothingWhenOpenedAsPhp(): void
    {
        $pending = new PendingInstalls($this->dir);
        $pending->begin('foo-1.0.0-pl');

        self::assertSame('', (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($pending->path())));
    }

    /** @dataProvider damaged */
    public function testDamagedFileIsAnError(string $content): void
    {
        $pending = new PendingInstalls($this->dir);
        file_put_contents($pending->path(), $content);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($pending->path());
        $pending->all();
    }

    public function damaged(): array
    {
        return [[''], ['{}'], ["<?php exit; ?>\n{\"foo\":"], ["<?php exit; ?>\n{\"foo\":[1]}"], ["<?php exit; ?>\n{\"foo\":\"../x\"}"]];
    }
}
