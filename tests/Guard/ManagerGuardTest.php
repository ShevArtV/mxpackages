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

    /** @dataProvider spellings */
    public function testAnySpellingOfChangingActionIsDenied(string $action): void
    {
        self::assertNotNull(ManagerGuard::denied('/connectors/index.php', $action));
    }

    public function spellings(): array
    {
        return [
            ['workspace//packages/install'],
            ['workspace/./packages/install'],
            ['workspace\\packages\\install'],
            ['workspace/..packages/install'],
            ['workspace/packages/version/../install'],
            ['workspace/packages/dependency/install'],
            ['workspace/providers/whatever'],
            ['workspace/remove'],
        ];
    }

    public function testRenamedConnectorsDirectoryIsCovered(): void
    {
        self::assertNotNull(ManagerGuard::denied('/srv/site/c-91af/index.php', 'workspace/packages/install'));
    }

    public function testOwnSettingCannotBeChanged(): void
    {
        $script = '/connectors/index.php';
        self::assertNotNull(ManagerGuard::denied($script, 'system/settings/update', ['key' => 'mxpackages.block_manager_install']));
        self::assertNotNull(ManagerGuard::denied($script, 'system/settings/updatefromgrid', ['data' => '{"key":"mx\\u0070ackages.block_manager_install"}']));
        self::assertNotNull(ManagerGuard::denied($script, 'context/setting/create', ['fk' => 'web', 'key' => 'MxPackages.block_manager_install']));
        self::assertNull(ManagerGuard::denied($script, 'system/settings/getlist', ['key' => 'mxpackages.']));
        self::assertNull(ManagerGuard::denied($script, 'system/settings/update', ['key' => 'site_name']));
    }

    public function testOtherActionsPass(): void
    {
        self::assertNull(ManagerGuard::denied('/connectors/index.php', 'resource/update'));
        self::assertNull(ManagerGuard::denied('/index.php', ''));
    }
}
