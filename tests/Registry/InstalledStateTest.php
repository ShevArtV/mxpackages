<?php

declare(strict_types=1);

namespace MxPackages\Tests\Registry;

use MxPackages\Log\Logger;
use MxPackages\Modx\Installer;
use MxPackages\Registry\InstalledState;
use MxPackages\Tests\Support\FakePackage;
use PHPUnit\Framework\TestCase;

final class InstalledStateTest extends TestCase
{
    private function site(FakePackage ...$packages): \modX
    {
        $modx = new \modX(['core_path' => sys_get_temp_dir() . '/']);
        $modx->objects['transport.modTransportPackage'] = $packages;

        return $modx;
    }

    public function testCurrentVersionIsTheOneInstalledLast(): void
    {
        $modx = $this->site(
            new FakePackage('foo-2.0.0-pl', '2026-01-01 10:00:00'),
            new FakePackage('foo-1.0.0-pl', '2026-02-01 10:00:00')
        );

        self::assertSame('1.0.0-pl', (new Installer($modx, new Logger($modx)))->installedVersion('Foo'));
        self::assertSame('1.0.0-pl', (new InstalledState($modx))->packages()['foo']['version']);
        self::assertSame('2026-01-01 10:00:00', (new InstalledState($modx))->packages()['foo']['first_installed']);
    }

    public function testSameDateMeansHigherVersion(): void
    {
        $modx = $this->site(
            new FakePackage('foo-2.0.0-pl', '2026-01-01 10:00:00'),
            new FakePackage('foo-1.0.0-pl', '2026-01-01 10:00:00')
        );

        self::assertSame('2.0.0-pl', (new Installer($modx, new Logger($modx)))->installedVersion('foo'));
        self::assertSame('2.0.0-pl', (new InstalledState($modx))->packages()['foo']['version']);
    }

    public function testRecordedSumIsValidOnlyForThatInstallation(): void
    {
        $record = ['mxpackages' => ['sha256' => 'abc', 'installed' => '2026-01-01 10:00:00']];
        $modx = $this->site(
            new FakePackage('foo-1.0.0-pl', '2026-01-01 10:00:00', ['attributes' => $record]),
            new FakePackage('bar-1.0.0-pl', '2026-03-01 10:00:00', ['attributes' => $record])
        );
        $state = (new InstalledState($modx))->packages();

        self::assertSame('abc', $state['foo']['sha256']);
        self::assertNull($state['bar']['sha256']);
    }
}
