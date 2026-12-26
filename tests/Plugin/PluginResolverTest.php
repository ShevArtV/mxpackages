<?php

declare(strict_types=1);

namespace MxPackages\Tests\Plugin;

use MxPackages\Tests\Support\FakeRecord;
use MxPackages\Tests\Support\ResolverModx;
use PHPUnit\Framework\TestCase;

/**
 * Резолвер плагина: настройки сайта (приоритет, выключенность) переживают обновление.
 */
final class PluginResolverTest extends TestCase
{
    /** @var string */
    private $core;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/stubs/xpdo.php';
        $this->core = sys_get_temp_dir() . '/mxp-resolver-' . bin2hex(random_bytes(4)) . '/';
        mkdir($this->core . 'components/mxpackages/elements/plugins', 0777, true);
        file_put_contents($this->file(), "<?php\nnew_code();\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->core));
    }

    private function file(): string
    {
        return $this->core . 'components/mxpackages/elements/plugins/mxpackages.plugin.php';
    }

    private function resolve(ResolverModx $modx, string $action = \xPDOTransport::ACTION_UPGRADE, string $name = 'plugin'): bool
    {
        $modx->config['core_path'] = $this->core;
        $transport = (object) ['xpdo' => $modx];
        $options = [\xPDOTransport::PACKAGE_ACTION => $action];

        return require dirname(__DIR__, 2) . '/modxbuilder/mxpackages/build/resolvers/' . $name . '.resolver.php';
    }

    private function site(array $plugin = []): ResolverModx
    {
        $modx = new ResolverModx();
        $modx->objects['modPlugin'] = [new FakeRecord($plugin + ['id' => 5, 'name' => 'mxPackages', 'plugincode' => 'old();', 'static' => 0, 'disabled' => 1])];
        $modx->objects['modPluginEvent'] = [new FakeRecord(['pluginid' => 5, 'event' => 'OnMODXInit', 'priority' => 7])];

        return $modx;
    }

    public function testUpdateKeepsPriorityAndDisabled(): void
    {
        $modx = $this->site();

        self::assertTrue($this->resolve($modx));
        self::assertCount(1, $modx->objects['modPlugin']);
        self::assertSame('new_code();', $modx->objects['modPlugin'][0]->get('plugincode'));
        self::assertSame(1, $modx->objects['modPlugin'][0]->get('disabled'));
        self::assertCount(1, $modx->objects['modPluginEvent']);
        self::assertSame(7, $modx->objects['modPluginEvent'][0]->get('priority'));
        self::assertSame([], $modx->logged);
    }

    public function testCleanInstallCreatesEnabledPlugin(): void
    {
        $modx = new ResolverModx();
        $modx->objects['modCategory'] = [new FakeRecord(['id' => 3, 'category' => 'mxPackages'])];

        self::assertTrue($this->resolve($modx, \xPDOTransport::ACTION_INSTALL));
        $plugin = $modx->objects['modPlugin'][0];
        self::assertSame(['mxPackages', 3, 0, 'new_code();'], [$plugin->get('name'), $plugin->get('category'), $plugin->get('disabled'), $plugin->get('plugincode')]);
        self::assertStringContainsString('Запрет установки', $plugin->get('description'));
        self::assertSame(
            ['pluginid' => $plugin->get('id'), 'event' => 'OnMODXInit', 'priority' => 0, 'propertyset' => 0],
            $modx->objects['modPluginEvent'][0]->fields
        );
        self::assertTrue($modx->objects['modPluginEvent'][0]->keysSet);
    }

    public function testInstallWithoutCategory(): void
    {
        $modx = new ResolverModx();

        self::assertTrue($this->resolve($modx));
        self::assertSame(0, $modx->objects['modPlugin'][0]->get('category'));
    }

    public function testStaticPluginKeepsItsCode(): void
    {
        $modx = $this->site(['static' => 1]);

        self::assertTrue($this->resolve($modx));
        self::assertSame('old();', $modx->objects['modPlugin'][0]->get('plugincode'));
    }

    public function testUnchangedPluginIsNotSaved(): void
    {
        foreach ([['plugincode' => 'new_code();'], ['static' => 1]] as $plugin) {
            $modx = $this->site($plugin);
            $modx->objects['modPlugin'][0]->onSave = static function (): bool {
                self::fail('плагин сохранён без изменений');
            };

            self::assertTrue($this->resolve($modx));
        }
    }

    public function testMissingFileChangesNothing(): void
    {
        unlink($this->file());
        $modx = $this->site();

        self::assertFalse($this->resolve($modx));
        self::assertSame('old();', $modx->objects['modPlugin'][0]->get('plugincode'));
        self::assertSame([[1, '[mxpackages] плагин не обновлён: не прочитан ' . $this->file()]], $modx->logged);
    }

    /** @dataProvider refusals */
    public function testDatabaseRefusalIsReported(string $class, string $text): void
    {
        $modx = new ResolverModx();
        $modx->refuse = $class;

        self::assertFalse($this->resolve($modx));
        self::assertSame([[1, '[mxpackages] ' . $text . ': база не приняла запись']], $modx->logged);
    }

    public function refusals(): array
    {
        return [['modPlugin', 'плагин не обновлён'], ['modPluginEvent', 'плагин не привязан к OnMODXInit']];
    }

    public function testUninstallDoesNothing(): void
    {
        $modx = new ResolverModx();

        self::assertTrue($this->resolve($modx, \xPDOTransport::ACTION_UNINSTALL));
        self::assertSame([], $modx->objects);
    }

    private function siteWithPackage(): ResolverModx
    {
        $modx = $this->site();
        $modx->objects['modSystemSetting'] = [new FakeRecord(['key' => 'mxpackages.block_manager_install'])];
        $modx->objects['modCategory'] = [new FakeRecord(['category' => 'Чужая']), new FakeRecord(['category' => 'mxPackages'])];

        return $modx;
    }

    public function testUninstallRemovesOwnRecordsOnly(): void
    {
        $modx = $this->siteWithPackage();

        self::assertTrue($this->resolve($modx, \xPDOTransport::ACTION_UNINSTALL, 'uninstall'));
        self::assertTrue($modx->objects['modPlugin'][0]->removed);
        self::assertTrue($modx->objects['modSystemSetting'][0]->removed);
        self::assertSame([false, true], array_column($modx->objects['modCategory'], 'removed'));
        self::assertSame([], $modx->logged);
    }

    public function testUninstallReportsRefusalAndGoesOn(): void
    {
        $modx = $this->siteWithPackage();
        $modx->objects['modPlugin'][0]->removable = false;

        self::assertTrue($this->resolve($modx, \xPDOTransport::ACTION_UNINSTALL, 'uninstall'));
        self::assertSame([[1, '[mxpackages] не удалось удалить modPlugin mxPackages']], $modx->logged);
        self::assertTrue($modx->objects['modCategory'][1]->removed);
    }

    public function testUpdateRemovesNothing(): void
    {
        $modx = $this->siteWithPackage();

        self::assertTrue($this->resolve($modx, \xPDOTransport::ACTION_UPGRADE, 'uninstall'));
        self::assertFalse($modx->objects['modPlugin'][0]->removed);
    }

    public function testArchiveCarriesNoPluginRecord(): void
    {
        self::assertNull(require dirname(__DIR__, 2) . '/modxbuilder/mxpackages/build/data/transport.plugins.php');
    }
}
