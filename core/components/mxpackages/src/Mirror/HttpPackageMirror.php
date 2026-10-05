<?php

declare(strict_types=1);

namespace MxPackages\Mirror;

use MxPackages\Http\Downloader;

/**
 * Зеркало за HTTP-префиксом — только чтение.
 *
 * Сценарий — сервер, которому запись в зеркало не выдана сознательно: взломанный
 * сайт иначе подменил бы дистрибутив всем остальным. Пополнять такое зеркало
 * нельзя: `add`/`update` вернут отказ, а не сделают вид, что всё получилось.
 *
 * Скачанное кладётся в локальный кэш и переиспользуется, если сумма совпала.
 */
final class HttpPackageMirror implements PackageMirrorInterface
{
    /** @var string */
    private $prefix;

    /** @var LocalPackageMirror */
    private $cache;

    /** @var Downloader */
    private $downloader;

    /** @var string */
    private $auth;

    /** @var string Ошибка последнего скачивания — для сообщений вызывающего. */
    private $lastError = '';

    public function __construct(string $prefix, LocalPackageMirror $cache, Downloader $downloader, string $auth = '')
    {
        $this->prefix = rtrim($prefix, '/') . '/';
        $this->cache = $cache;
        $this->downloader = $downloader;
        $this->auth = $auth;
    }

    /** Без логина и пароля: строка уходит в вывод и логи. */
    public function describe(): string
    {
        return $this->prefix;
    }

    /**
     * Проверить наличие, не скачивая, здесь нечем: HEAD-запрос не везде отдают
     * так же, как GET. Отвечаем «есть»; ошибку поймает fetch, а сумму — вызывающий.
     */
    public function has(string $archive): bool
    {
        return true;
    }

    public function fetch(string $archive, string $expectedSha256): ?string
    {
        $cached = $this->cache->localPath($archive);
        if ($cached !== null && $expectedSha256 !== '' && hash_file('sha256', $cached) === $expectedSha256) {
            return $cached;
        }

        $target = $this->cache->ensureWritable()
            ? $this->cache->path() . $archive
            : sys_get_temp_dir() . '/' . $archive;

        $error = $this->downloader->download($this->prefix . rawurlencode($archive), $target, $this->auth);
        $this->lastError = (string) $error;

        return $error === null ? $target : null;
    }

    public function lastError(): string
    {
        return $this->lastError;
    }

    public function localPath(string $archive): ?string
    {
        return $this->cache->localPath($archive);
    }

    public function put(string $source, string $archive, string $sha256, bool $force = false): array
    {
        return [
            'success' => false,
            'message' => "зеркало {$this->prefix} доступно только на чтение: положить архив по HTTP нельзя."
                . ' Вводите пакет там, где зеркало — каталог или s3://',
            'changed' => false,
        ];
    }

    public function publish(string $source, string $archive, string $sha256, bool $dryRun = false): array
    {
        return $this->put($source, $archive, $sha256);
    }

    public function drop(string $archive): string
    {
        $this->cache->drop($archive);

        return 'зеркало доступно только на чтение — архив в нём остался';
    }

    public function listArchives(): array
    {
        return [];
    }
}
