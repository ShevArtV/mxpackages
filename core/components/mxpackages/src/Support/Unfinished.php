<?php

declare(strict_types=1);

namespace MxPackages\Support;

/**
 * Шаги, которые нельзя бросить на полпути молча: если процесс завершился посреди
 * шага (`exit` в чужом коде, ошибка PHP), выполняется его обработчик, а код
 * завершения становится ненулевым — `exit` без аргумента иначе дал бы 0.
 */
final class Unfinished
{
    /** @var array<int, array{pid: int, onAbort: callable}> */
    private static $steps = [];

    /** @var int */
    private static $last = 0;

    /**
     * @param callable $onAbort `function (): string` — убрать за собой и вернуть сообщение.
     * @return int Номер шага для end().
     */
    public static function begin(callable $onAbort): int
    {
        if (self::$last === 0) {
            register_shutdown_function([self::class, 'abort']);
        }
        self::$steps[++self::$last] = ['pid' => (int) getmypid(), 'onAbort' => $onAbort];

        return self::$last;
    }

    public static function end(int $step): void
    {
        unset(self::$steps[$step]);
    }

    /** @internal Вызывается при завершении процесса. */
    public static function abort(): void
    {
        // Дочерний процесс чужого кода шагов родителя не бросал.
        $steps = array_filter(self::$steps, static function (array $step): bool {
            return $step['pid'] === (int) getmypid();
        });
        self::$steps = [];
        if ($steps === []) {
            return;
        }
        foreach (array_reverse($steps) as $step) {
            try {
                $message = (string) $step['onAbort']();
            } catch (\Throwable $e) {
                $message = $e->getMessage();
            }
            if ($message !== '') {
                echo PHP_EOL . '✗ ' . $message . PHP_EOL;
            }
        }
        exit(1);
    }
}
