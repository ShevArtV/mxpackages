<?php

declare(strict_types=1);

namespace MxPackages\Tests\Support;

use MxPackages\Support\Files;
use MxPackages\Support\TempDir;
use PHPUnit\Framework\TestCase;

final class FilesTest extends TestCase
{
    public function testLinkIsRemovedButNotItsTarget(): void
    {
        $dir = new TempDir();
        $base = dirname($dir->path('x'));
        mkdir($base . '/outside');
        file_put_contents($base . '/outside/keep', 'x');
        mkdir($base . '/packages/foo', 0755, true);
        symlink($base . '/outside', $base . '/packages/link');
        symlink($base . '/outside', $base . '/packages/foo/link');

        Files::removeTree($base . '/packages/link', $base . '/packages');
        Files::removeTree($base . '/packages/foo', $base . '/packages');

        self::assertSame(['.', '..'], scandir($base . '/packages'));
        self::assertFileExists($base . '/outside/keep');
    }

    public function testBaseItselfIsNotRemoved(): void
    {
        $dir = new TempDir();
        $base = dirname($dir->path('x'));
        mkdir($base . '/packages');

        foreach ([$base . '/packages/', $base . '/packages/.', $base . '/packages/..', $base] as $path) {
            try {
                Files::removeTree($path, $base . '/packages');
                self::fail($path);
            } catch (\InvalidArgumentException $e) {
                self::assertDirectoryExists($base . '/packages');
            }
        }
    }

    public function testComponentDirectoryIsClosed(): void
    {
        self::assertSame(Files::DENY_HTACCESS, file_get_contents(dirname(__DIR__, 2) . '/core/components/mxpackages/.htaccess'));
    }

    public function testTemporaryDirectoryIsPrivateAndDisappears(): void
    {
        $dir = new TempDir();
        $base = dirname($dir->path('x'));
        file_put_contents($dir->path('x'), 'x');
        self::assertSame(0700, fileperms($base) & 0777);
        unset($dir);
        self::assertDirectoryDoesNotExist($base);
    }
}
