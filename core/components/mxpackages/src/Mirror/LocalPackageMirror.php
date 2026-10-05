<?php

declare(strict_types=1);

namespace MxPackages\Mirror;

/**
 * Зеркало в локальном каталоге.
 *
 * Это либо само зеркало (каталог на сервере, который раздаёт архивы остальным
 * по HTTP), либо кэш поверх удалённого зеркала (см. S3PackageMirror) — код в
 * обоих случаях один и тот же.
 */
final class LocalPackageMirror implements PackageMirrorInterface
{
    /** @var string Путь с завершающим слэшем. */
    private $path;

    public function __construct(string $path)
    {
        $this->path = rtrim($path, '/') . '/';
    }

    public function describe(): string
    {
        return $this->path;
    }

    public function path(): string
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

        return is_readable($path) ? $path : null;
    }

    public function put(string $source, string $archive, string $sha256, bool $force = false): array
    {
        if (!$this->ensureWritable()) {
            return ['success' => false, 'message' => "не удалось создать каталог зеркала {$this->path}", 'changed' => false];
        }

        $target = $this->path . $archive;
        if (realpath($source) === realpath($target)) {
            return ['success' => true, 'message' => 'архив уже на месте', 'changed' => false];
        }

        // Тот же файл под тем же именем — не операция. Иной файл — расхождение с
        // реестром, которое молча перезаписывать нельзя (см. интерфейс).
        if (is_file($target)) {
            $existing = hash_file('sha256', $target);
            if ($existing === $sha256) {
                return ['success' => true, 'message' => 'архив уже в зеркале, сумма совпала', 'changed' => false];
            }
            if (!$force) {
                return [
                    'success' => false,
                    'message' => "в зеркале уже лежит {$archive} с другой суммой ({$existing}); перезапись — только с --force",
                    'changed' => false,
                ];
            }
        }

        if (!@copy($source, $target)) {
            return ['success' => false, 'message' => "не удалось скопировать архив в {$this->path}", 'changed' => false];
        }

        return ['success' => true, 'message' => 'архив положен в зеркало', 'changed' => true];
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

        $existing = $this->localPath($archive);
        if ($existing !== null) {
            return hash_file('sha256', $existing) === $sha256
                ? ['success' => true, 'message' => 'архив на месте', 'changed' => false]
                : ['success' => false, 'message' => 'в зеркале архив с другой суммой', 'changed' => false];
        }

        return ['success' => true, 'message' => 'план: положить в зеркало', 'changed' => true];
    }

    public function drop(string $archive): string
    {
        $path = $this->path . $archive;
        if ($archive === '' || !is_file($path)) {
            return 'архива в зеркале не было';
        }

        return @unlink($path) ? 'архив удалён из зеркала' : 'не удалось удалить архив из зеркала';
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
     * Каталог существует и доступен на запись. Используется и как кэш поверх
     * удалённого зеркала — там от результата зависит, куда качать архив.
     */
    public function ensureWritable(): bool
    {
        if (!is_dir($this->path) && !@mkdir($this->path, 0755, true) && !is_dir($this->path)) {
            return false;
        }

        return is_writable($this->path);
    }
}
