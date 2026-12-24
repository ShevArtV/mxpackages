<?php

declare(strict_types=1);

namespace MxPackages\Registry;

use MxPackages\Mirror\PackageMirrorInterface;
use MxPackages\Modx\Installer;
use MxPackages\Modx\ProviderClient;

/**
 * Всё, с чем работают команды реестра: MODX, реестр, зеркало, установщик,
 * провайдеры — плюс общие операции над ними.
 */
class Workspace
{
    /** @var \modX */
    private $modx;

    /** @var LockFile */
    private $lock;

    /** @var Installer */
    private $installer;

    /** @var PackageMirrorInterface */
    private $mirror;

    /** @var ProviderClient */
    private $providers;

    public function __construct(
        \modX $modx,
        LockFile $lock,
        Installer $installer,
        PackageMirrorInterface $mirror,
        ProviderClient $providers
    ) {
        $this->modx = $modx;
        $this->lock = $lock;
        $this->installer = $installer;
        $this->mirror = $mirror;
        $this->providers = $providers;
    }

    public function modx(): \modX
    {
        return $this->modx;
    }

    public function lock(): LockFile
    {
        return $this->lock;
    }

    public function installer(): Installer
    {
        return $this->installer;
    }

    public function mirror(): PackageMirrorInterface
    {
        return $this->mirror;
    }

    public function providers(): ProviderClient
    {
        return $this->providers;
    }

    /**
     * Положить архив в зеркало.
     *
     * ⚠️ Успех — условие записи в реестр: иначе реестр сослался бы на архив,
     * которого нет ни у кого, кроме этой машины.
     *
     * @return array{success: bool, message: string, changed: bool}
     */
    public function putToMirror(string $source, string $archive, bool $force = false): array
    {
        return $this->mirror->put($source, $archive, (string) hash_file('sha256', $source), $force);
    }

    /**
     * Архив записи реестра в локальном файле, сверенный по sha256.
     *
     * @param array<string, mixed> $entry
     * @return array{path: string|null, error: string}
     */
    public function fetchVerified(array $entry): array
    {
        $archive = (string) ($entry['archive'] ?? '');
        $path = $this->mirror->fetch($archive, (string) ($entry['sha256'] ?? ''));
        if ($path === null) {
            $why = method_exists($this->mirror, 'lastError') ? (string) $this->mirror->lastError() : '';

            return ['path' => null, 'error' => "архива {$archive} нет в зеркале" . ($why !== '' ? " ({$why})" : '')];
        }
        $mismatch = self::verifyChecksum($path, (string) ($entry['sha256'] ?? ''));

        return $mismatch === null ? ['path' => $path, 'error' => ''] : ['path' => null, 'error' => $mismatch];
    }

    /**
     * Расхождение sha256 — всегда ошибка: ставим только зафиксированный архив.
     */
    public static function verifyChecksum(string $path, string $expected): ?string
    {
        if ($expected === '') {
            return 'в реестре нет sha256 архива — ставить нельзя, зафиксируйте пакет заново командой update';
        }
        $actual = hash_file('sha256', $path);

        return $actual === $expected ? null : "sha256 не совпал: в реестре {$expected}, у архива {$actual}";
    }
}
