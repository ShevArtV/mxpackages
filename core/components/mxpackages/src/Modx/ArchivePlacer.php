<?php

declare(strict_types=1);

namespace MxPackages\Modx;

use MxPackages\Support\Files;
use MxPackages\Support\Signature;

/** Готовит core/packages/ к установке: проверенный архив и никакой старой распаковки. */
final class ArchivePlacer
{
    /**
     * Положить архив в core/packages/ и убрать прежнюю распаковку.
     *
     * Сверяется именно копия: источник мог смениться между проверкой и копированием.
     * Распаковка удаляется всегда: ядро разворачивает zip, только если каталога
     * ещё нет, и иначе поставило бы то, что в нём лежит.
     *
     * @throws \RuntimeException Почему положить не удалось.
     */
    public static function place(string $signature, string $archivePath, string $sha256, string $packagesPath): void
    {
        if (!is_readable($archivePath)) {
            throw new \RuntimeException("архив недоступен: {$archivePath}");
        }
        $target = $packagesPath . Signature::archive($signature);
        $copy = Files::copyBeside($archivePath, $target);
        if ($copy === null) {
            throw new \RuntimeException("не удалось скопировать архив в {$packagesPath}");
        }
        if (!hash_equals($sha256, (string) hash_file('sha256', $copy))) {
            @unlink($copy);
            throw new \RuntimeException("sha256 архива {$signature} не совпал с ожидаемым — не ставлю");
        }

        $unpacked = $packagesPath . $signature;
        Files::removeTree($unpacked, $packagesPath);
        clearstatcache();
        if (file_exists($unpacked) || is_link($unpacked)) {
            @unlink($copy);
            throw new \RuntimeException("не удалось удалить прежнюю распаковку {$unpacked} — проверьте права");
        }
        if (!@rename($copy, $target)) {
            @unlink($copy);
            throw new \RuntimeException("не удалось записать {$target}");
        }
    }
}
