<?php

declare(strict_types=1);

namespace MxPackages\Cli;

final class Output
{
    public function line(string $text = ''): void
    {
        echo self::masked($text) . PHP_EOL;
    }

    /**
     * Таблица с выравниванием по ширине колонок.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, string>            $headers ключ строки => заголовок
     */
    public function table(array $rows, array $headers): void
    {
        if (!$rows) {
            $this->line('  (пусто)');

            return;
        }
        $rows = array_map(static function (array $row): array {
            return array_map(static function ($value): string {
                return self::masked((string) $value);
            }, $row);
        }, $rows);
        $widths = [];
        foreach ($headers as $key => $title) {
            $widths[$key] = mb_strlen($title);
            foreach ($rows as $row) {
                $widths[$key] = max($widths[$key], mb_strlen((string) ($row[$key] ?? '')));
            }
        }

        $render = static function (array $values) use ($widths): string {
            $cells = [];
            foreach ($widths as $key => $width) {
                $value = (string) ($values[$key] ?? '');
                $cells[] = $value . str_repeat(' ', $width - mb_strlen($value));
            }

            return '  ' . rtrim(implode('  ', $cells));
        };

        $this->line($render($headers));
        foreach ($rows as $row) {
            $this->line($render($row));
        }
    }

    /** Логин и пароль в адресах не печатаем: вывод уходит в журналы CI. */
    private static function masked(string $text): string
    {
        return (string) preg_replace('~://[^/\s@]+@~', '://***@', $text);
    }

    public static function megabytes(int $bytes): string
    {
        return number_format($bytes / 1048576, 1, '.', ' ') . ' МБ';
    }
}
