<?php

declare(strict_types=1);

namespace MxPackages\Cli;

/**
 * Разбор `mxpackages <команда> [имя] [--ключ=значение] [--флаг]`.
 */
final class Arguments
{
    /** @var array<int, string> */
    private $positional = [];

    /** @var array<string, string|bool> */
    private $options = [];

    /**
     * @param array<int, string> $argv без имени скрипта
     */
    public function __construct(array $argv)
    {
        foreach ($argv as $arg) {
            if (strpos($arg, '--') === 0) {
                $pair = explode('=', substr($arg, 2), 2);
                $this->options[$pair[0]] = $pair[1] ?? true;
                continue;
            }
            $this->positional[] = $arg;
        }
    }

    public function positional(int $index): ?string
    {
        return $this->positional[$index] ?? null;
    }

    public function flag(string $name): bool
    {
        return !empty($this->options[$name]);
    }

    public function value(string $name): ?string
    {
        $value = $this->options[$name] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
