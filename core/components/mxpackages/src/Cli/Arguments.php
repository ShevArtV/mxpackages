<?php

declare(strict_types=1);

namespace MxPackages\Cli;

/**
 * Разбор `mxpackages <команда> [имя] [--ключ=значение] [--флаг]`.
 *
 * Разбор строгий: команда ставит и удаляет код сайта, поэтому опечатка в ключе —
 * ошибка, а не молча пропущенное слово.
 */
final class Arguments
{
    private const NAME_NONE = 0;
    private const NAME_OPTIONAL = 1;
    private const NAME_REQUIRED = 2;

    private const ADD = ['source', 'file', 'version', 'sha256', 'id', 'force'];
    private const COMMON = ['config', 'apply', 'allow-root'];
    private const FLAGS = ['apply', 'allow-root', 'downgrade', 'check', 'force'];

    /** Команда → нужно ли имя пакета и какие ключи она понимает сверх общих. */
    private const COMMANDS = [
        'help' => [self::NAME_OPTIONAL, []],
        'status' => [self::NAME_NONE, []],
        'install' => [self::NAME_NONE, ['downgrade']],
        'reinstall' => [self::NAME_REQUIRED, []],
        'publish' => [self::NAME_NONE, []],
        'warm' => [self::NAME_NONE, []],
        'add' => [self::NAME_REQUIRED, self::ADD],
        'update' => [self::NAME_OPTIONAL, ['check', 'source', 'file', 'version', 'sha256', 'id', 'force']],
        'remove' => [self::NAME_REQUIRED, []],
        'lock' => [self::NAME_NONE, ['force']],
        'prune' => [self::NAME_NONE, ['keep']],
        'mirror-prune' => [self::NAME_NONE, ['keep', 'also']],
        'providers' => [self::NAME_NONE, []],
    ];

    /** @var array<int, string> */
    private $positional = [];

    /** @var array<string, string|bool> */
    private $options = [];

    /**
     * @param array<int, string> $argv без имени скрипта
     * @throws \InvalidArgumentException
     */
    public function __construct(array $argv)
    {
        $raw = [];
        foreach ($argv as $arg) {
            if (strpos($arg, '--') === 0) {
                $pair = explode('=', substr($arg, 2), 2);
                $raw[$pair[0]] = $pair[1] ?? null;
            } elseif ($arg !== '' && $arg[0] === '-') {
                throw new \InvalidArgumentException("Непонятный аргумент {$arg}: ключи пишутся с двумя дефисами");
            } else {
                $this->positional[] = $arg;
            }
        }

        $command = $this->command();
        if (!isset(self::COMMANDS[$command])) {
            throw new \InvalidArgumentException("Неизвестная команда: {$command}. Есть: " . implode(', ', array_keys(self::COMMANDS)));
        }
        $this->readOptions($command, $raw);
        $this->checkName($command);
    }

    public function command(): string
    {
        return $this->positional[0] ?? 'help';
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

        return is_string($value) ? $value : null;
    }

    public function number(string $name, int $default): int
    {
        return isset($this->options[$name]) ? (int) $this->options[$name] : $default;
    }

    /**
     * @param array<string|int, string|null> $raw
     */
    private function readOptions(string $command, array $raw): void
    {
        $allowed = array_merge(self::COMMANDS[$command][1], self::COMMON);
        foreach ($raw as $name => $value) {
            $name = (string) $name;
            if (!in_array($name, $allowed, true)) {
                throw new \InvalidArgumentException("Команда {$command} не знает ключа --{$name}. Есть: --" . implode(', --', $allowed));
            }
            if (in_array($name, self::FLAGS, true)) {
                $this->options[$name] = self::boolean($name, $value);
                continue;
            }
            if ($value === null || trim($value) === '') {
                throw new \InvalidArgumentException("Ключу --{$name} нужно значение: --{$name}=<значение>");
            }
            if ($name === 'keep' && preg_match('/^\d{1,6}\z/', $value) !== 1) {
                throw new \InvalidArgumentException('Ключу --keep нужно целое число от 0');
            }
            $this->options[$name] = $value;
        }
    }

    private static function boolean(string $name, ?string $value): bool
    {
        switch (strtolower($value ?? 'true')) {
            case 'true':
            case '1':
            case 'yes':
            case 'on':
                return true;
            case 'false':
            case '0':
            case 'no':
            case 'off':
                return false;
        }
        throw new \InvalidArgumentException("Ключ --{$name} пишется без значения либо с true/false");
    }

    private function checkName(string $command): void
    {
        $mode = self::COMMANDS[$command][0];
        $extra = array_slice($this->positional, $mode === self::NAME_NONE ? 1 : 2);
        if ($extra) {
            throw new \InvalidArgumentException("Лишнее в команде {$command}: " . implode(' ', $extra));
        }
        $required = $mode === self::NAME_REQUIRED || ($command === 'update' && !$this->flag('check'));
        if ($required && ($this->positional[1] ?? '') === '') {
            throw new \InvalidArgumentException("Не задано имя пакета: mxpackages {$command} <имя>");
        }
    }
}
