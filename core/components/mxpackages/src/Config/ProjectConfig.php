<?php

declare(strict_types=1);

namespace MxPackages\Config;

use MxPackages\Http\Downloader;

/**
 * Настройки проекта: где лежит реестр, откуда брать архивы, что делать после установки.
 *
 * Конфиг — PHP-файл, возвращающий массив (образец — `docs/config.example.php`).
 * Относительные пути считаются от каталога самого конфига: файл обычно лежит в
 * репозитории проекта рядом с реестром, и пути в нём не должны зависеть от того,
 * откуда запущена команда.
 *
 * Адрес зеркала разово переопределяется переменной `MXPACKAGES_MIRROR` — ею
 * пользуются CI и ручные прогоны, не трогая файл.
 */
final class ProjectConfig
{
    public const ENV_MIRROR = 'MXPACKAGES_MIRROR';

    /** @var string */
    private $modxRoot;

    /** @var string */
    private $lockPath;

    /** @var string */
    private $providersPath;

    /** @var string */
    private $mirror;

    /** @var string */
    private $httpAuth;

    /** @var string|null */
    private $cachePath;

    /** @var string */
    private $awsCli;

    /** @var string|null */
    private $migrationsConfig;

    /** @var array<int, callable> */
    private $afterInstall;

    /** @var int */
    private $userId;

    /** @var bool */
    private $allowHttp;

    /** @var bool */
    private $confirmSha256;

    /** @var int */
    private $maxDownloadBytes;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(array $data, string $baseDir)
    {
        $baseDir = rtrim($baseDir, '/') . '/';
        $path = static function ($value) use ($baseDir): ?string {
            $value = trim((string) $value);
            if ($value === '') {
                return null;
            }

            return $value[0] === '/' ? $value : $baseDir . $value;
        };

        $this->modxRoot = rtrim((string) ($path($data['modx_root'] ?? '') ?? $baseDir), '/') . '/';
        $this->lockPath = $path($data['lock'] ?? '') ?? $baseDir . 'packages.lock.php';
        $this->providersPath = $path($data['providers'] ?? '') ?? $baseDir . 'providers.php';
        $this->cachePath = $path($data['cache_path'] ?? '');
        $this->migrationsConfig = $path($data['migrations_config'] ?? '');
        $this->httpAuth = (string) ($data['http_auth'] ?? '');
        $this->awsCli = (string) (($data['aws_cli'] ?? '') ?: 'aws');
        $this->userId = (int) (($data['user'] ?? 0) ?: 1);

        $this->allowHttp = ($data['allow_http'] ?? false) === true;
        $this->confirmSha256 = ($data['confirm_sha256'] ?? true) !== false;
        $this->maxDownloadBytes = (int) (($data['max_download_bytes'] ?? 0) ?: Downloader::MAX_BYTES);

        $mirror = (string) ($data['mirror'] ?? '');
        $this->mirror = preg_match('#^(s3|https?)://#i', $mirror) ? $mirror : (string) ($path($mirror) ?? '');

        $hooks = $data['after_install'] ?? [];
        $this->afterInstall = array_values(array_filter(is_array($hooks) ? $hooks : [$hooks], 'is_callable'));
    }

    public static function fromFile(string $file): self
    {
        if (!is_readable($file)) {
            throw new \RuntimeException("Конфиг mxPackages не найден: {$file}");
        }
        $data = include $file;
        if (!is_array($data)) {
            throw new \RuntimeException("Конфиг mxPackages должен возвращать массив: {$file}");
        }

        return new self($data, dirname((string) realpath($file)));
    }

    /** Каталог MODX, где лежит `config.core.php`. */
    public function modxRoot(): string
    {
        return $this->modxRoot;
    }

    public function lockPath(): string
    {
        return $this->lockPath;
    }

    public function providersPath(): string
    {
        return $this->providersPath;
    }

    /**
     * Адрес зеркала: переменная окружения, затем конфиг. Пустая строка —
     * локальный каталог-кэш (см. MirrorFactory).
     */
    public function mirror(): string
    {
        $env = trim((string) getenv(self::ENV_MIRROR));

        return $env !== '' ? $env : $this->mirror;
    }

    /** `логин:пароль` для HTTP-зеркала за basic auth; пусто — без авторизации. */
    public function httpAuth(): string
    {
        return $this->httpAuth;
    }

    /** Каталог кэша зеркала; null — `core/packages-mirror/` сайта. */
    public function cachePath(): ?string
    {
        return $this->cachePath;
    }

    public function awsCli(): string
    {
        return $this->awsCli;
    }

    /** Конфиг mxMigrations: туда `remove` пишет миграцию удаления. */
    public function migrationsConfig(): ?string
    {
        return $this->migrationsConfig;
    }

    /**
     * Обработчики после успешной установки: `function (\modX $modx, string $signature): string`.
     * Возвращённая строка дописывается к сообщению об установке.
     *
     * @return array<int, callable>
     */
    public function afterInstall(): array
    {
        return $this->afterInstall;
    }

    /** Разрешить адреса http:// (зеркало во внутренней сети); по умолчанию только https. */
    public function allowHttp(): bool
    {
        return $this->allowHttp;
    }

    /** Требовать `--sha256` при установке пакета от провайдера (`add`, `update`). */
    public function confirmSha256(): bool
    {
        return $this->confirmSha256;
    }

    /** Предел размера одного скачиваемого архива. */
    public function maxDownloadBytes(): int
    {
        return $this->maxDownloadBytes;
    }

    /** Пользователь для процессоров `workspace/packages/*`: им нужно право `packages`. */
    public function userId(): int
    {
        return $this->userId;
    }
}
