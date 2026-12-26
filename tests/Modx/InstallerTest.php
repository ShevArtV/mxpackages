<?php

declare(strict_types=1);

namespace MxPackages\Tests\Modx;

use MxPackages\Log\Logger;
use MxPackages\Modx\Installer;
use MxPackages\Tests\Support\FakePackage;
use MxPackages\Tests\Support\Sandbox;
use PHPUnit\Framework\TestCase;

final class InstallerTest extends TestCase
{
    private const PACKAGE = 'transport.modTransportPackage';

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

    private function installer(): Installer
    {
        return new Installer($this->box->modx, new Logger($this->box->modx));
    }

    public function testLeftoverUnpackedDirectoryIsNeverUsed(): void
    {
        $source = $this->box->archive('foo-1.0.0-pl', 'src');
        $this->box->archive('foo-1.0.0-pl', 'core/packages'); // тот же архив уже лежит
        $unpacked = $this->box->root . '/core/packages/foo-1.0.0-pl';
        mkdir($unpacked);
        file_put_contents($unpacked . '/manifest.php', 'чужое');
        $this->box->modx->objects[self::PACKAGE] = [new FakePackage('foo-1.0.0-pl')];

        $seen = null;
        $this->box->modx->onProcessor = static function (string $action) use ($unpacked, &$seen): ?string {
            if ($action === 'workspace/packages/install') {
                $seen = is_file($unpacked . '/manifest.php');
            }

            return null;
        };
        $result = $this->installer()->installArchive('foo-1.0.0-pl', $this->box->root . '/src/' . $source['archive'], 0, $source['sha256']);

        self::assertTrue($result['success'], $result['message']);
        self::assertFalse($seen);
    }

    public function testCopiedArchiveIsCheckedAgainstExpectedSum(): void
    {
        $source = $this->box->archive('foo-1.0.0-pl', 'src');
        $this->box->modx->objects[self::PACKAGE] = [new FakePackage('foo-1.0.0-pl')];

        $result = $this->installer()->installArchive('foo-1.0.0-pl', $this->box->root . '/src/' . $source['archive'], 0, str_repeat('0', 64));

        self::assertFalse($result['success']);
        self::assertSame([], $this->box->modx->processors);
        self::assertSame([], glob($this->box->root . '/core/packages/*'));
    }

    public function testInstallWithoutExpectedSumIsRefused(): void
    {
        $source = $this->box->archive('foo-1.0.0-pl', 'src');

        self::assertFalse($this->installer()->installArchive('foo-1.0.0-pl', $this->box->root . '/src/' . $source['archive'])['success']);
        self::assertSame([], $this->box->modx->processors);
    }

    /** Установить foo-2.0.0-pl с обработчиком процессора. */
    private function upgrade(?callable $onInstall, ?FakePackage $package = null): array
    {
        $source = $this->box->archive('foo-2.0.0-pl', 'src');
        $package = $package ?: new FakePackage('foo-2.0.0-pl', '2026-01-02 10:00:00');
        $this->box->modx->objects[self::PACKAGE] = [new FakePackage('foo-1.0.0-pl', '2026-01-01 10:00:00'), $package];
        $this->box->modx->onProcessor = static function (string $action, array $properties, \modX $modx) use ($onInstall): ?string {
            return $action === 'workspace/packages/install' && $onInstall ? $onInstall($modx) : null;
        };

        return $this->installer()->installArchive('foo-2.0.0-pl', $this->box->root . '/src/' . $source['archive'], 0, $source['sha256']);
    }

    public function testMarkIsSetBeforeProcessorAndRemovedAfterSuccess(): void
    {
        $during = null;
        $result = $this->upgrade(function () use (&$during): ?string {
            $during = $this->installer()->pending()->all();

            return null;
        });

        self::assertTrue($result['success'], $result['message']);
        self::assertSame(['foo' => 'foo-2.0.0-pl'], $during);
        self::assertSame([], $this->installer()->pending()->all());
    }

    /** @dataProvider failures */
    public function testAnyFailureOfInstallationKeepsTheMark(callable $onInstall): void
    {
        self::assertFalse($this->upgrade($onInstall)['success']);
        self::assertSame(['foo' => 'foo-2.0.0-pl'], $this->installer()->pending()->all());

        self::assertFalse($this->upgrade($onInstall)['success']);
        self::assertSame(['foo' => 'foo-2.0.0-pl'], $this->installer()->pending()->all());

        self::assertTrue($this->upgrade(null)['success']);
        self::assertSame([], $this->installer()->pending()->all());
    }

    public function failures(): array
    {
        return [
            'процессор вернул ошибку' => [static function (): string {
                return 'сбой';
            }],
            'ошибка PHP' => [static function (): void {
                throw new \Error('Call to undefined function');
            }],
            'резолвер вернул false' => [static function (\modX $modx): ?string {
                $modx->log(\modX::LOG_LEVEL_ERROR, 'xPDOVehicle resolver failed: type php (/x/foo.resolver)');

                return null;
            }],
            'скрипт вернул false' => [static function (\modX $modx): ?string {
                $modx->log(\modX::LOG_LEVEL_ERROR, 'xPDOScriptVehicle execution failed: (/x/foo.php)');

                return null;
            }],
        ];
    }

    public function testResultThatWasNotSavedKeepsTheMark(): void
    {
        $package = new FakePackage('foo-2.0.0-pl', '2026-01-02 10:00:00');
        $package->saves = false;

        self::assertFalse($this->upgrade(null, $package)['success']);
        self::assertSame(['foo' => 'foo-2.0.0-pl'], $this->installer()->pending()->all());
    }

    public function testRefusalBeforeInstallationRestoresTheMark(): void
    {
        $package = new FakePackage('foo-2.0.0-pl');
        $package->unsatisfied = ['bar' => '>=1.0'];

        self::assertFalse($this->upgrade(null, $package)['success']);
        self::assertSame([], $this->installer()->pending()->all());

        $this->installer()->pending()->begin('foo-1.5.0-pl');
        self::assertFalse($this->upgrade(null, $package)['success']);
        self::assertSame(['foo' => 'foo-1.5.0-pl'], $this->installer()->pending()->all());
    }

    public function testUninstallClearsTheMark(): void
    {
        $this->box->modx->objects[self::PACKAGE] = [new FakePackage('foo-2.0.0-pl')];
        $this->installer()->pending()->begin('foo-2.0.0-pl');

        self::assertStringStartsWith('снят', $this->installer()->uninstall(['foo'])['foo']);
        self::assertSame('foo-2.0.0-pl', $this->box->modx->processors[0][1]['signature']);
        self::assertSame([], $this->installer()->pending()->all());
    }

    public function testFailedUninstallLeavesTheMark(): void
    {
        $this->box->modx->objects[self::PACKAGE] = [new FakePackage('foo-2.0.0-pl', '2026-01-02 10:00:00')];
        $this->box->modx->onProcessor = static function (string $action): ?string {
            return $action === 'workspace/packages/uninstall' ? 'файл занят' : null;
        };

        self::assertStringStartsWith('не удалось снять', $this->installer()->uninstall(['foo'])['foo']);
        self::assertSame(['foo' => 'foo-2.0.0-pl'], $this->installer()->pending()->all());
    }

    /**
     * Ядро при сбросе кэша зовёт OnCacheUpdate и пишет include-файл плагина из
     * $modx->pluginCache, если он там есть, иначе — через getObject().
     *
     * @dataProvider signatures
     */
    public function testPluginLoadedBeforeInstallationDoesNotReturnToCache(string $current): void
    {
        $seen = null;
        $modx = $this->box->modx;
        $modx->pluginRows = [26 => ['id' => 26, 'plugincode' => 'прежний код'], 63 => ['id' => 63, 'plugincode' => 'чужой']];
        $modx->pluginCache = $modx->pluginRows;
        $modx->objects[self::PACKAGE] = [
            new FakePackage($current, '2026-01-01 10:00:00'),
            new FakePackage('foo-2.0.0-pl', $current === 'foo-2.0.0-pl' ? '2026-01-01 10:00:00' : null),
        ];
        $modx->onProcessor = static function (string $action, array $properties, \modX $modx) use (&$seen): ?string {
            $modx->pluginRows[26]['plugincode'] = 'новый код';
            $seen = [$modx->pluginCache[26]['plugincode'] ?? 'через getObject', $modx->pluginCache[63]['plugincode'] ?? 'через getObject'];

            return null;
        };
        $source = $this->box->archive('foo-2.0.0-pl', 'src');

        $result = $this->installer()->installArchive('foo-2.0.0-pl', $this->box->root . '/src/' . $source['archive'], 0, $source['sha256']);

        self::assertTrue($result['success'], $result['message']);
        self::assertSame(['новый код', 'чужой'], $seen);
    }

    public function signatures(): array
    {
        return ['обновление' => ['foo-1.0.0-pl'], 'повторная установка' => ['foo-2.0.0-pl'], 'откат' => ['foo-3.0.0-pl']];
    }

    public function testRemovedPluginIsNotCalledFromMemory(): void
    {
        $seen = null;
        $modx = $this->box->modx;
        $modx->pluginRows = [26 => ['id' => 26, 'plugincode' => 'снимаемый'], 63 => ['id' => 63, 'plugincode' => 'чужой']];
        $modx->pluginCache = $modx->pluginRows;
        $modx->objects[self::PACKAGE] = [new FakePackage('foo-2.0.0-pl', '2026-01-02 10:00:00')];
        $modx->onProcessor = static function (string $action, array $properties, \modX $modx) use (&$seen): ?string {
            unset($modx->pluginRows[26]);
            $seen = $seen ?? [isset($modx->pluginCache[26]), isset($modx->pluginCache[63])];

            return null;
        };

        self::assertStringStartsWith('снят', $this->installer()->uninstall(['foo'])['foo']);
        self::assertSame([false, true], $seen);
    }
}
