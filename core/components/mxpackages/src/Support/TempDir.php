<?php

declare(strict_types=1);

namespace MxPackages\Support;

/**
 * Личный временный каталог: случайное имя, доступ только владельцу.
 * Удаляется вызовом remove() либо вместе с объектом.
 */
final class TempDir
{
    /** @var string */
    private $path;

    public function __construct()
    {
        $this->path = rtrim(sys_get_temp_dir(), '/') . '/mxpackages-' . bin2hex(random_bytes(12));
        if (!@mkdir($this->path, 0700)) {
            throw new \RuntimeException("не удалось создать временный каталог {$this->path}");
        }
    }

    public function path(string $file = ''): string
    {
        return $file === '' ? $this->path : $this->path . '/' . $file;
    }

    public function remove(): void
    {
        if (is_dir($this->path)) {
            Files::removeTree($this->path, dirname($this->path));
        }
    }

    public function __destruct()
    {
        $this->remove();
    }
}
