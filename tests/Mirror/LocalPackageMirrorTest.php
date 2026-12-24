<?php

declare(strict_types=1);

namespace MxPackages\Tests\Mirror;

use PHPUnit\Framework\TestCase;
use MxPackages\Mirror\LocalPackageMirror;

/**
 * Локальное зеркало: главное здесь — неразрушающая запись.
 */
final class LocalPackageMirrorTest extends TestCase
{
    /** @var string */
    private $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mxp-mirror-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/mirror', 0777, true);
        mkdir($this->root . '/src', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/*/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->root . '/mirror');
        @rmdir($this->root . '/src');
        @rmdir($this->root);
    }

    private function sourceFile(string $name, string $content): string
    {
        $path = $this->root . '/src/' . $name;
        file_put_contents($path, $content);

        return $path;
    }

    private function mirror(): LocalPackageMirror
    {
        return new LocalPackageMirror($this->root . '/mirror');
    }

    public function testPutStoresArchive(): void
    {
        $source = $this->sourceFile('a.transport.zip', 'payload');
        $result = $this->mirror()->put($source, 'a.transport.zip', hash('sha256', 'payload'));

        self::assertTrue($result['success']);
        self::assertTrue($result['changed']);
        self::assertFileExists($this->root . '/mirror/a.transport.zip');
    }

    /**
     * Повторная заливка того же архива — не операция. Иначе `add` на уже
     * заведённый пакет каждый раз трогал бы зеркало без причины.
     */
    public function testPuttingSameArchiveTwiceChangesNothing(): void
    {
        $source = $this->sourceFile('a.transport.zip', 'payload');
        $sha = hash('sha256', 'payload');
        $mirror = $this->mirror();
        $mirror->put($source, 'a.transport.zip', $sha);

        $result = $mirror->put($source, 'a.transport.zip', $sha);

        self::assertTrue($result['success']);
        self::assertFalse($result['changed']);
    }

    /**
     * Ключевая проверка: другой архив под тем же именем не перезаписывается.
     * Имя объекта равно signature пакета, и подмена содержимого разошлась бы с
     * sha256 в чужих реестрах — их установка встала бы на проверке суммы.
     */
    public function testDifferentContentUnderSameNameIsRefused(): void
    {
        $mirror = $this->mirror();
        $mirror->put($this->sourceFile('a.transport.zip', 'payload'), 'a.transport.zip', hash('sha256', 'payload'));

        $other = $this->sourceFile('other.zip', 'tampered');
        $result = $mirror->put($other, 'a.transport.zip', hash('sha256', 'tampered'));

        self::assertFalse($result['success']);
        self::assertStringContainsString('--force', $result['message']);
        self::assertSame('payload', file_get_contents($this->root . '/mirror/a.transport.zip'));
    }

    public function testForceOverwrites(): void
    {
        $mirror = $this->mirror();
        $mirror->put($this->sourceFile('a.transport.zip', 'payload'), 'a.transport.zip', hash('sha256', 'payload'));

        $other = $this->sourceFile('other.zip', 'tampered');
        $result = $mirror->put($other, 'a.transport.zip', hash('sha256', 'tampered'), true);

        self::assertTrue($result['success']);
        self::assertSame('tampered', file_get_contents($this->root . '/mirror/a.transport.zip'));
    }

    public function testListAndDrop(): void
    {
        $mirror = $this->mirror();
        $mirror->put($this->sourceFile('a.transport.zip', 'one'), 'a.transport.zip', hash('sha256', 'one'));
        $mirror->put($this->sourceFile('b.transport.zip', 'two'), 'b.transport.zip', hash('sha256', 'two'));

        self::assertSame(['a.transport.zip', 'b.transport.zip'], array_keys($mirror->listArchives()));

        $mirror->drop('a.transport.zip');

        self::assertSame(['b.transport.zip'], array_keys($mirror->listArchives()));
    }

    /** Копия кладётся рядом, сверяется и ставится на место целиком. */
    public function testArchiveIsPlacedAsWhole(): void
    {
        $dir = sys_get_temp_dir() . '/mxp-m-' . bin2hex(random_bytes(4));
        mkdir($dir . '/src', 0777, true);
        file_put_contents($dir . '/src/a', 'one');
        $mirror = new LocalPackageMirror($dir . '/mirror');

        $wrong = $mirror->put($dir . '/src/a', 'a-1.0.0-pl.transport.zip', hash('sha256', 'другое'));
        self::assertFalse($wrong['success']);
        self::assertFalse($mirror->has('a-1.0.0-pl.transport.zip'));

        self::assertTrue($mirror->put($dir . '/src/a', 'a-1.0.0-pl.transport.zip', hash('sha256', 'one'))['success']);
        self::assertSame(['.', '..', 'a-1.0.0-pl.transport.zip'], scandir($dir . '/mirror'));
        exec('rm -rf ' . escapeshellarg($dir));
    }
}
