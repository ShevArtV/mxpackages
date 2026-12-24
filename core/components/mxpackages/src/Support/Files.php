<?php

declare(strict_types=1);

namespace MxPackages\Support;

final class Files
{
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
}
