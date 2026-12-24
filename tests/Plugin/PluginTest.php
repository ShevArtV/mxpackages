<?php

declare(strict_types=1);

namespace MxPackages\Tests\Plugin;

use PHPUnit\Framework\TestCase;

/**
 * Плагин под веб-SAPI: сайт обязан открываться при любом состоянии файлов пакета.
 */
final class PluginTest extends TestCase
{
    private function execute(string $corePath): string
    {
        $code = 'define("MODX_CORE_PATH", "/nope/");'
            . 'require ' . var_export(dirname(__DIR__) . '/stubs/modX.php', true) . ';'
            . '$modx = new modX(["mxpackages.block_manager_install" => true, "mxpackages.core_path" => ' . var_export($corePath, true) . ']);'
            . '$modx->event = (object) ["name" => "OnMODXInit"];'
            . '$source = str_replace(["<?php", "PHP_SAPI"], ["", "\'fpm\'"], file_get_contents('
            . var_export(dirname(__DIR__, 2) . '/core/components/mxpackages/elements/plugins/mxpackages.plugin.php', true) . '));'
            . '(function () use ($modx, $source) { eval($source); })(); echo "alive:", count($modx->logged);';

        return (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1');
    }

    public function testMissingPackageFilesDoNotBreakSite(): void
    {
        self::assertSame('alive:1', $this->execute('/nope/'));
    }

    public function testBrokenPackageFilesDoNotBreakSite(): void
    {
        $dir = sys_get_temp_dir() . '/mxp-plugin-' . bin2hex(random_bytes(4)) . '/';
        mkdir($dir);
        file_put_contents($dir . 'autoload.php', '<?php syntax error');

        self::assertSame('alive:1', $this->execute($dir));
        exec('rm -rf ' . escapeshellarg($dir));
    }
}
