<?php

declare(strict_types=1);

namespace MxPackages\Tests\Registry;

use PHPUnit\Framework\TestCase;
use MxPackages\Registry\LockFile;

/**
 * Порядок записей в реестре пакетов — это порядок установки (#2608-15).
 *
 * Проверяется единственная нетривиальная часть: объявленные зависимости
 * поднимаются выше зависимых, а в остальном исходный (исторический) порядок
 * сохраняется. Ошибка здесь тихая: пакеты встанут не в том порядке, и заметно
 * это станет только на чистом сервере.
 */
final class LockFileTest extends TestCase
{
    /**
     * @param array<int, string> $requires
     * @return array{requires: array<int, string>}
     */
    private function entry(array $requires = []): array
    {
        return ['requires' => $requires];
    }

    public function testDependencyIsRaisedAboveDependent(): void
    {
        $sorted = LockFile::sortByDependencies([
            'UpgradeMODX' => $this->entry(['guzzle7']),
            'Guzzle7' => $this->entry(),
        ]);

        self::assertSame(['Guzzle7', 'UpgradeMODX'], array_keys($sorted));
    }

    public function testOriginalOrderSurvivesWhenNothingIsDeclared(): void
    {
        $sorted = LockFile::sortByDependencies([
            'sdStore' => $this->entry(),
            'dbAdmin' => $this->entry(),
            'ClientConfig' => $this->entry(),
        ]);

        self::assertSame(['sdStore', 'dbAdmin', 'ClientConfig'], array_keys($sorted));
    }

    /**
     * Зависимость объявляется в нижнем регистре («minishop2»), а ключом реестра
     * служит package_name как его пишет MODX («miniShop2»).
     */
    public function testDependencyIsMatchedCaseInsensitively(): void
    {
        $sorted = LockFile::sortByDependencies([
            'msaltcart' => $this->entry(['minishop2']),
            'msproductdiscounts' => $this->entry(['minishop2']),
            'miniShop2' => $this->entry(),
        ]);

        self::assertSame(['miniShop2', 'msaltcart', 'msproductdiscounts'], array_keys($sorted));
    }

    /**
     * Зависимость вне реестра (её ставит не наш lock) порядок не ломает.
     */
    public function testUnknownDependencyIsIgnored(): void
    {
        $sorted = LockFile::sortByDependencies([
            'msaltcart' => $this->entry(['minishop2']),
            'Ace' => $this->entry(),
        ]);

        self::assertSame(['msaltcart', 'Ace'], array_keys($sorted));
    }

    /**
     * Взаимная ссылка не должна уводить обход в бесконечную рекурсию.
     */
    public function testCycleDoesNotHang(): void
    {
        $sorted = LockFile::sortByDependencies([
            'first' => $this->entry(['second']),
            'second' => $this->entry(['first']),
        ]);

        self::assertCount(2, $sorted);
        self::assertSame(['second', 'first'], array_keys($sorted));
    }

    public function testWriteReadRoundtripKeepsFieldOrderAndRequires(): void
    {
        $path = sys_get_temp_dir() . '/mxp-lock-' . bin2hex(random_bytes(4)) . '/packages.lock.php';
        $lock = new LockFile($path);
        $entries = [
            'pdoTools' => [
                'requires' => ['Fenom'],
                'sha256' => str_repeat('a', 64),
                'version' => '3.0.2-pl',
                'signature' => 'pdotools-3.0.2-pl',
                'origin' => 'modstore.pro',
                'archive' => 'pdotools-3.0.2-pl.transport.zip',
                'size' => 10,
            ],
        ];
        $lock->write($entries);

        $read = $lock->read();
        self::assertSame(['version', 'signature', 'origin', 'archive', 'sha256', 'size', 'requires'], array_keys($read['pdoTools']));
        self::assertSame(['Fenom'], $read['pdoTools']['requires']);
        self::assertSame(10, $read['pdoTools']['size']);
        exec('rm -rf ' . escapeshellarg(dirname($path)));
    }

    private function file(string $content): LockFile
    {
        $path = sys_get_temp_dir() . '/mxp-lock-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($path, $content);
        $this->files[] = $path;

        return new LockFile($path);
    }

    /** @var array<int, string> */
    private $files = [];

    protected function tearDown(): void
    {
        array_map('unlink', array_filter($this->files, 'file_exists'));
    }

    public function testMissingFileIsAnErrorExceptForCommandsThatCreateIt(): void
    {
        $lock = new LockFile(sys_get_temp_dir() . '/mxp-nope/packages.lock.php');
        self::assertSame([], $lock->readOrEmpty());

        $this->expectException(\RuntimeException::class);
        $lock->read();
    }

    /** @dataProvider broken */
    public function testBrokenFileIsAnError(string $content): void
    {
        $this->expectException(\RuntimeException::class);
        $this->file($content)->readOrEmpty();
    }

    public function broken(): array
    {
        return [
            'не массив' => ['<?php return 1;'],
            'пустой файл' => [''],
            'чужое имя архива' => ["<?php return ['a' => ['version' => '1', 'signature' => 'a-1.0.0-pl', 'archive' => '../a-1.0.0-pl.transport.zip']];"],
            'пустая signature' => ["<?php return ['a' => ['version' => '1', 'signature' => '', 'archive' => '.transport.zip']];"],
        ];
    }

    public function testWriteKeepsLinkAndModeAndLeavesNoTemporaryFiles(): void
    {
        $dir = sys_get_temp_dir() . '/mxp-lock-' . bin2hex(random_bytes(4));
        mkdir($dir . '/real', 0755, true);
        file_put_contents($dir . '/real/lock.php', '<?php return [];');
        chmod($dir . '/real/lock.php', 0640);
        symlink($dir . '/real/lock.php', $dir . '/lock.php');

        (new LockFile($dir . '/lock.php'))->write([]);

        self::assertTrue(is_link($dir . '/lock.php'));
        self::assertSame(0640, fileperms($dir . '/real/lock.php') & 0777);
        self::assertSame(['.', '..', 'lock.php'], scandir($dir . '/real'));
        exec('rm -rf ' . escapeshellarg($dir));
    }

    public function testKeyIsFoundCaseInsensitively(): void
    {
        $lock = ['pdoTools' => [], 'miniShop2' => []];
        self::assertSame('pdoTools', LockFile::keyOf($lock, 'PDOTOOLS'));
        self::assertNull(LockFile::keyOf($lock, 'Ace'));
    }
}
