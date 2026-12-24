<?php

declare(strict_types=1);

namespace MxPackages\Support;

/**
 * Проверка имён, из которых собираются пути: signature, имя архива, имя пакета.
 *
 * Всё, что пришло извне (ответ провайдера, реестр, имя файла, аргумент команды),
 * проходит здесь до первого обращения к диску.
 */
final class Signature
{
    private const SIGNATURE = '/^[A-Za-z0-9_][A-Za-z0-9_.]*-v?\d[A-Za-z0-9_.\-]*\z/';
    private const NAME = '/^[\p{L}\p{N}_][\p{L}\p{N} _.\-+&(),!]*\z/u';
    private const EXTENSION = '.transport.zip';

    public static function isValid(string $signature): bool
    {
        return strlen($signature) <= 200
            && strpos($signature, '..') === false
            && preg_match(self::SIGNATURE, $signature) === 1;
    }

    /** @throws \InvalidArgumentException */
    public static function assert(string $signature): string
    {
        if (!self::isValid($signature)) {
            throw new \InvalidArgumentException('недопустимая signature: ' . self::printable($signature)
                . ' (ожидается вид name-1.2.3-pl)');
        }

        return $signature;
    }

    public static function archive(string $signature): string
    {
        return self::assert($signature) . self::EXTENSION;
    }

    /**
     * Signature из имени архива.
     *
     * @throws \InvalidArgumentException
     */
    public static function fromArchive(string $archive): string
    {
        if (substr($archive, -strlen(self::EXTENSION)) !== self::EXTENSION) {
            throw new \InvalidArgumentException('недопустимое имя архива: ' . self::printable($archive)
                . ' (ожидается name-1.2.3-pl' . self::EXTENSION . ')');
        }

        return self::assert(substr($archive, 0, -strlen(self::EXTENSION)));
    }

    /**
     * Имя пакета: буквы, цифры, пробел и `_ . - + & ( ) , !`.
     *
     * @throws \InvalidArgumentException
     */
    public static function assertName(string $name): string
    {
        if (strlen($name) > 200 || preg_match(self::NAME, $name) !== 1) {
            throw new \InvalidArgumentException('недопустимое имя пакета: ' . self::printable($name));
        }

        return $name;
    }

    /** `sendit-2.8.5-pl` → `sendit`. */
    public static function identifier(string $signature): string
    {
        return explode('-', $signature, 2)[0];
    }

    /** Чужая строка для вывода: без управляющих символов и не длиннее 120. */
    public static function printable(string $value): string
    {
        $clean = (string) preg_replace('/[^\x20-\x7E\x{A0}-\x{FFFF}]/u', '?', $value);

        return '«' . (string) preg_replace('/^(.{120}).+$/us', '$1…', $clean) . '»';
    }
}
