<?php

declare(strict_types=1);

namespace MxPackages\Tests\Config;

use MxPackages\Config\ProjectConfig;
use PHPUnit\Framework\TestCase;

final class ProjectConfigTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv(ProjectConfig::ENV_MIRROR);
    }

    public function testRelativePathsAreResolvedFromConfigDir(): void
    {
        $config = new ProjectConfig(['modx_root' => '../public', 'mirror' => 'mirror', 'lock' => '/abs/lock.php'], '/srv/site/config');

        self::assertSame('/srv/site/config/../public/', $config->modxRoot());
        self::assertSame('/srv/site/config/mirror', $config->mirror());
        self::assertSame('/abs/lock.php', $config->lockPath());
        self::assertSame('/srv/site/config/providers.php', $config->providersPath());
    }

    public function testDefaults(): void
    {
        $config = new ProjectConfig([], '/srv/site');

        self::assertSame('/srv/site/', $config->modxRoot());
        self::assertSame('/srv/site/packages.lock.php', $config->lockPath());
        self::assertSame('', $config->mirror());
        self::assertNull($config->cachePath());
        self::assertNull($config->migrationsConfig());
        self::assertSame('aws', $config->awsCli());
        self::assertSame(1, $config->userId());
    }

    public function testRemoteMirrorIsNotTurnedIntoPath(): void
    {
        self::assertSame('s3://bucket/pkg/', (new ProjectConfig(['mirror' => 's3://bucket/pkg/'], '/x'))->mirror());
        self::assertSame('https://m.example/pkg/', (new ProjectConfig(['mirror' => 'https://m.example/pkg/'], '/x'))->mirror());
    }

    public function testEnvironmentOverridesMirror(): void
    {
        putenv(ProjectConfig::ENV_MIRROR . '=s3://other/');

        self::assertSame('s3://other/', (new ProjectConfig(['mirror' => 'mirror'], '/x'))->mirror());
    }

    public function testOnlyCallableHooksAreKept(): void
    {
        $hook = static function (): string {
            return '';
        };
        $config = new ProjectConfig(['after_install' => [$hook, 'no_such_function_mxp']], '/x');

        self::assertSame([$hook], $config->afterInstall());
        self::assertCount(1, (new ProjectConfig(['after_install' => $hook], '/x'))->afterInstall());
    }

    public function testMissingFileIsAnError(): void
    {
        $this->expectException(\RuntimeException::class);
        ProjectConfig::fromFile('/nonexistent/mxpackages.php');
    }
}
