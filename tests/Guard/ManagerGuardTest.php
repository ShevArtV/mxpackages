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

    public function testNeighbourSectionsWork(): void
    {
        foreach (['lexicon/updatefromgrid', 'lexicon/create', 'lexicon/getlist', 'theme/getlist', 'namespace/getlist', 'namespace/create', 'namespace/update', 'namespace/remove'] as $action) {
            self::assertNull(ManagerGuard::denied('/connectors/index.php', 'workspace/' . $action, ['name' => 'minishop2']), $action);
        }
        self::assertNull(ManagerGuard::denied('/connectors/index.php', 'workspace/namespace/removemultiple', ['namespaces' => 'a,b']));
        self::assertNull(ManagerGuard::denied('/connectors/index.php', 'workspace/namespace/getlist', ['name' => 'mxpackages']));
        self::assertNull(ManagerGuard::denied('/connectors/index.php', 'workspace/namespace/update', ['name' => 'a', 'path' => '/сайт/']));
    }

    /** @dataProvider ownNamespace */
    public function testOwnNamespaceCannotBeChanged(string $action, array $params): void
    {
        self::assertNotNull(ManagerGuard::denied('/connectors/index.php', 'workspace/namespace/' . $action, $params));
    }

    public function ownNamespace(): array
    {
        return [
            ['remove', ['name' => 'mxpackages']],
            ['remove', ['name' => 'MxPackages ']],
            ['remove', ['name' => "mxp\u{00E1}ckages"]],
            ['removemultiple', ['namespaces' => 'a, mxpackages,b']],
            ['updatefromgrid', ['data' => '{"name":"mx\\u0070ackages"}']],
        ];
    }

    public function testPackageProcessorsAreClosedThroughNeighbourSections(): void
    {
        foreach (['workspace/lexicon/../packages/install', 'workspace/lexicon/packages/install', 'workspace/packages', 'workspace/providers'] as $action) {
            self::assertNotNull(ManagerGuard::denied('/connectors/index.php', $action), $action);
        }
        self::assertNotNull(ManagerGuard::denied('/connectors/index.php', 'system/settings/update', ['key' => "mxp\u{00E1}ckages.block_manager_install"]));
    }
}
