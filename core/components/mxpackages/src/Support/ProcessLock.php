<?php

declare(strict_types=1);

namespace MxPackages\Support;

/**
 * Одна меняющая команда за раз: вторая ждёт первую.
 *
 * Держится на flock, поэтому после обрыва процесса снимается сама.
 */
final class ProcessLock
{
    /** @var resource|null */
    private $handle;

    /** @param resource $handle */
    private function __construct($handle)
    {
        $this->handle = $handle;
    }

    /** @throws \RuntimeException */
    public static function acquire(string $file, int $waitSeconds): self
    {
        // Файл мог создать другой пользователь: для блокировки хватает чтения.
        $handle = @fopen($file, 'c') ?: @fopen($file, 'r');
        if (!$handle) {
            throw new \RuntimeException("не открыть файл блокировки {$file}: проверьте права на каталог");
        }
        $deadline = microtime(true) + $waitSeconds;
        while (!flock($handle, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($handle);
                throw new \RuntimeException("уже идёт другая команда mxpackages (блокировка {$file}): дождитесь её и повторите");
            }
            usleep(200000);
        }

        return new self($handle);
    }

    public function release(): void
    {
        if ($this->handle) {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
            $this->handle = null;
        }
    }
}
