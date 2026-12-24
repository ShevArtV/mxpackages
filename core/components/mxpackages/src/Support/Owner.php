<?php

declare(strict_types=1);

namespace MxPackages\Support;

/**
 * Запуск не от владельца сайта: созданные файлы потом не откроет сам сайт.
 */
final class Owner
{
    public static function refusal(int $user, int $owner, bool $allowRoot): ?string
    {
        if ($user !== 0 || $owner === 0 || $allowRoot) {
            return null;
        }

        return 'запуск от root, а файлы сайта принадлежат ' . self::name($owner)
            . ': запустите от этого пользователя или добавьте --allow-root';
    }

    public static function warning(int $user, int $owner): ?string
    {
        return $user === $owner ? null : 'запуск от ' . self::name($user) . ', а файлы сайта принадлежат '
            . self::name($owner) . ' — проверьте права на новые файлы в core/';
    }

    /**
     * Владелец каталога, в который пишет сам сайт; null — узнать нельзя.
     */
    public static function ofSite(string $corePath): ?int
    {
        $owner = @fileowner(is_dir($corePath . 'cache') ? $corePath . 'cache' : $corePath);

        return $owner === false ? null : $owner;
    }

    private static function name(int $id): string
    {
        $info = function_exists('posix_getpwuid') ? posix_getpwuid($id) : false;

        return $info ? (string) $info['name'] : "uid {$id}";
    }
}
