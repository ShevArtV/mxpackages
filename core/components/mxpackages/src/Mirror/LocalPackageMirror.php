<?php

declare(strict_types=1);

namespace MxPackages\Mirror;

use MxPackages\Support\Files;
use MxPackages\Support\TempDir;

if (!interface_exists(PackageMirrorInterface::class)) {
    exit; // файл открыт напрямую, мимо автозагрузки
}

/**
 * Зеркало в локальном каталоге.
 *
 * Это либо само зеркало (каталог на сервере, который раздаёт архивы остальным
 * по HTTP), либо кэш поверх удалённого зеркала — код в обоих случаях один.
 */
final class LocalPackageMirror implements PackageMirrorInterface
{
    /** @var string Путь с завершающим слэшем. */
    private $path;

    /** @var bool Каталог внутри сайта: наружу его раздавать нельзя. */
    private $private;

    /** @var array<int, TempDir> Скачанное мимо недоступного кэша; живёт, пока жив объект. */
    private $temporary = [];

    public function __construct(string $path, bool $private = false)
    {
        $this->path = rtrim($path, '/') . '/';
        $this->private = $private;
    }

    public function describe(): string
    {
        return $this->path;
    }

    public function has(string $archive): bool
    {
        return is_readable($this->path . $archive);
    }

    public function fetch(string $archive, string $expectedSha256): ?string
    {
        return $this->localPath($archive);
    }

    public function localPath(string $archive): ?string
    {
        $path = $this->path . $archive;

        return is_file($path) && is_readable($path) ? $path : null;
    }

    public function put(string $source, string $archive, string $sha256, bool $force = false): array
    {
        if (!$this->ensureWritable()) {
            return self::result(false, "каталог зеркала {$this->path} недоступен на запись");
        }

        $target = $this->path . $archive;
        $present = $this->compare($target, $archive, $sha256, $force);
        if ($present !== null) {
            return $present;
        }

        $copy = Files::copyBeside($source, $target);
        if ($copy === null) {
            return self::result(false, "не удалось скопировать архив в {$this->path}");
        }
        if (hash_file('sha256', $copy) !== $sha256) {
            @unlink($copy);

            return self::result(false, 'сумма архива изменилась при копировании — в зеркало не кладу');
        }
        if ($force ? @rename($copy, $target) : Files::placeNew($copy, $target)) {
            return self::result(true, 'архив положен в зеркало', true);
        }
        @unlink($copy);

        // Пока копировали, архив положил кто-то другой: тот же — хорошо, иной — отказ.
        return $this->compare($target, $archive, $sha256, false)
            ?? self::result(false, "не удалось записать {$target}");
    }

    /**
     * Что делать с уже лежащим файлом; null — класть новый.
     *
     * @return array{success: bool, message: string, changed: bool}|null
     */
    private function compare(string $target, string $archive, string $sha256, bool $force): ?array
    {
        clearstatcache();
        if (!is_file($target)) {
            return null;
        }
        $existing = (string) hash_file('sha256', $target);
        if ($existing === $sha256) {
            return self::result(true, 'архив уже в зеркале, сумма совпала');
        }

        return $force ? null : self::result(
            false,
            "в зеркале уже лежит {$archive} с другой суммой ({$existing}); перезапись — только с --force"
        );
    }

    /**
     * У каталога метки суммы нет как понятия: файл либо лежит, либо нет, а
     * содержимое проверяется чтением. Поэтому publish здесь — это put.
     */
    public function publish(string $source, string $archive, string $sha256, bool $dryRun = false): array
    {
        if (!$dryRun) {
            return $this->put($source, $archive, $sha256);
        }

        return $this->compare($this->path . $archive, $archive, $sha256, false)
            ?? self::result(true, 'план: положить в зеркало', true);
    }

    /** Удалить архив: только для явной чистки каталога (`mirror-prune`). */
    public function drop(string $archive): bool
    {
        return is_file($this->path . $archive) && @unlink($this->path . $archive);
    }

    public function listArchives(): array
    {
        $found = [];
        foreach (glob($this->path . '*.transport.zip') ?: [] as $path) {
            $found[basename($path)] = (int) filesize($path);
        }

        return $found;
    }

    /**
     * Принять скачиваемый архив в кэш.
     *
     * Качается во временный файл, на место ставится готовым. Кэш недоступен на
     * запись — архив остаётся в закрытом временном каталоге: установка важнее
     * переиспользования.
     *
     * @param callable(string): bool $download Скачать по указанному пути.
     */
    public function receive(string $archive, callable $download): ?string
    {
        $cached = $this->ensureWritable();
        $temporary = new TempDir();
        $path = $cached ? $this->path . '.mxp-' . bin2hex(random_bytes(8)) . '.tmp' : $temporary->path($archive);
        if (!$download($path)) {
            @unlink($path);

            return null;
        }
        if (!$cached) {
            $this->temporary[] = $temporary;

            return $path;
        }
        if (!@rename($path, $this->path . $archive)) {
            @unlink($path);

            return null;
        }

        return $this->path . $archive;
    }

    private function ensureWritable(): bool
    {
        if (!is_dir($this->path) && !@mkdir($this->path, 0755, true) && !is_dir($this->path)) {
            return false;
        }
        if (!is_writable($this->path)) {
            return false;
        }
        if ($this->private && !is_file($this->path . '.htaccess')) {
            @file_put_contents($this->path . '.htaccess', Files::DENY_HTACCESS);
        }

        return true;
    }

    /**
     * @return array{success: bool, message: string, changed: bool}
     */
    private static function result(bool $success, string $message, bool $changed = false): array
    {
        return ['success' => $success, 'message' => $message, 'changed' => $changed];
    }

    public function withdraw(string $archive, string $sha256): bool
    {
        return is_file($this->path . $archive)
            && hash_file('sha256', $this->path . $archive) === $sha256
            && $this->drop($archive);
    }
}
