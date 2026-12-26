<?php

declare(strict_types=1);

namespace MxPackages\Tests\Modx;

use MxPackages\Modx\LivePlugins;
use PHPUnit\Framework\TestCase;

class LivePluginsTest extends TestCase
{
    public function testRowIsReadFromDatabaseOnEveryCall(): void
    {
        $modx = new \modX();
        $plugins = new LivePlugins($modx);
        self::assertFalse(isset($plugins['7']));

        $modx->pluginRows[7] = ['id' => 7, 'plugincode' => 'первый'];
        self::assertTrue(isset($plugins['7']));
        self::assertSame('первый', $plugins['7']['plugincode']);

        $modx->pluginRows[7]['plugincode'] = 'второй';
        self::assertSame('второй', $plugins[7]['plugincode']);
    }

    public function testDatabaseFailureMeansNoPlugin(): void
    {
        $modx = new \modX();
        $modx->pluginRows[7] = ['id' => 7];
        $modx->dbFails = true;

        self::assertFalse(isset((new LivePlugins($modx))[7]));
    }

    public function testMemoryDoesNotReplaceDatabase(): void
    {
        $modx = new \modX();
        $modx->pluginRows[7] = ['id' => 7, 'plugincode' => 'из базы'];
        $plugins = new LivePlugins($modx);

        $plugins[7] = ['id' => 7, 'plugincode' => 'из памяти'];
        self::assertSame('из базы', $plugins[7]['plugincode']);
        unset($plugins[7]);
        self::assertTrue(isset($plugins[7]));
    }

    /** Без modScript ядро не найдёт родителя modPlugin; id из карты событий — строка. */
    public function testQueryIsBuiltForKernel(): void
    {
        $modx = new \modX();
        (new LivePlugins($modx))['7'];

        self::assertSame(['modScript'], $modx->loadedClasses);
        self::assertSame([['id' => 7]], $modx->queries);
    }
}
