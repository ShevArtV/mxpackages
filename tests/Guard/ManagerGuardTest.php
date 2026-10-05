<?php

declare(strict_types=1);

namespace MxPackages\Tests\Guard;

use MxPackages\Guard\ManagerGuard;
use PHPUnit\Framework\TestCase;

final class ManagerGuardTest extends TestCase
{
    public function testInstallThroughConnectorIsDenied(): void
    {
        self::assertSame('workspace/packages/install', ManagerGuard::denied('/connectors/index.php', 'workspace/packages/install'));
    }

    public function testActionIsNormalizedLikeCore(): void
    {
        self::assertSame('workspace/packages/upload', ManagerGuard::denied('/connectors/index.php', ' /Workspace/Packages/Upload/ '));
        self::assertSame('workspace/providers/update', ManagerGuard::denied('C:\\modx\\connectors\\index.php', 'workspace/providers/update'));
    }

    public function testReadOnlyActionsPass(): void
    {
        self::assertNull(ManagerGuard::denied('/connectors/index.php', 'workspace/packages/getlist'));
        self::assertNull(ManagerGuard::denied('/connectors/index.php', 'workspace/providers/getlist'));
    }

    public function testOtherScriptsPass(): void
    {
        self::assertNull(ManagerGuard::denied('/index.php', 'workspace/packages/install'));
        self::assertNull(ManagerGuard::denied('/assets/components/x/connector.php', 'workspace/packages/install'));
    }
}
