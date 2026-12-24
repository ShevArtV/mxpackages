<?php

declare(strict_types=1);

namespace MxPackages\Support;

final class Files
{
    /** Каталог внутри сайта наружу не раздаётся (Apache 2.4 и 2.2). */
    public const DENY_HTACCESS = "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
        . "<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n";

    /**
     * Поставить временный файл на место, только если место свободно.
     */
    public static function placeNew(string $temporary, string $target): bool
    {
        if (@link($temporary, $target)) {
            @unlink($temporary);

            return true;
        }
        clearstatcache();

        // Файловая система без жёстких ссылок: остаётся обычная замена.
        return !file_exists($target) && @rename($temporary, $target);
    }

    /**
     * Удалить каталог со всем содержимым. Ссылки удаляются сами, их цели — нет.
     *
     * @param string $base Каталог, строго внутри которого должна лежать цель.
     * @return int Сколько байт занимали удалённые файлы.
     * @throws \InvalidArgumentException Цель вне $base.
     */
    public static function removeTree(string $dir, string $base): int
    {
        $dir = rtrim($dir, '/');
        $name = basename($dir);
        $parent = realpath(dirname($dir));
        $root = realpath($base);
        if ($name === '' || $name === '.' || $name === '..' || $parent === false || $root === false
            || strpos(rtrim($parent, '/') . '/', rtrim($root, '/') . '/') !== 0) {
            throw new \InvalidArgumentException("каталог {$dir} вне {$base} — не удаляю");
        }
        if (is_link($dir)) {
            @unlink($dir);

            return 0;
        }
        if (!is_dir($dir)) {
            return 0;
        }

        $size = 0;
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($item->getPathname());
                continue;
            }
            $size += $item->isLink() ? 0 : $item->getSize();
            @unlink($item->getPathname());
        }
        @rmdir($dir);

        return $size;
    }

    public static function dirSize(string $dir): int
    {
        if (!is_dir($dir)) {
            return 0;
        }
        $size = 0;
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($items as $item) {
            if ($item->isFile() && !$item->isLink()) {
                $size += $item->getSize();
            }
        }

        return $size;
    }

    /**
     * Скопировать во временный файл рядом с целью; на место его ставит вызывающий
     * (rename или link), поэтому недописанную цель никто не увидит.
     *
     * @return string|null Путь временного файла; null — копия не удалась.
     */
    public static function copyBeside(string $source, string $target): ?string
    {
        $temporary = dirname($target) . '/.mxp-' . bin2hex(random_bytes(8)) . '.tmp';
        if (!@copy($source, $temporary)) {
            @unlink($temporary);

            return null;
        }

        return $temporary;
    }

    /**
     * Заменить содержимое файла целиком: читатель увидит либо прежний файл, либо
     * новый. Ссылка остаётся ссылкой, права прежнего файла сохраняются.
     *
     * @throws \RuntimeException
     */
    public static function replace(string $path, string $content): void
    {
        $target = is_link($path) ? (realpath($path) ?: $path) : $path;
        $temporary = dirname($target) . '/.mxp-' . bin2hex(random_bytes(8)) . '.tmp';
        $mode = is_file($target) ? fileperms($target) & 0777 : 0666 & ~umask();
        if (@file_put_contents($temporary, $content) !== strlen($content)
            || !@chmod($temporary, $mode) || !@rename($temporary, $target)) {
            @unlink($temporary);
            throw new \RuntimeException("не удалось записать {$path}: проверьте права на каталог");
        }
    }
}
