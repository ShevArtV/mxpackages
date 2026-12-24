<?php

declare(strict_types=1);

namespace MxPackages\Tests\Support;

use MxPackages\Mirror\PackageMirrorInterface;

/**
 * Зеркало-протокол: запоминает обращения, архивы берёт из заданного каталога.
 */
final class FakeMirror implements PackageMirrorInterface
{
    /** @var array<int, string> */
    public $fetched = [];

    /** @var array<int, string> */
    public $put = [];

    /** @var array<int, string> */
    public $published = [];

    /** @var string */
    private $dir;

    public function __construct(string $dir)
    {
        $this->dir = rtrim($dir, '/') . '/';
    }

    public function describe(): string
    {
        return 'протокол';
    }

    public function has(string $archive): bool
    {
        return is_file($this->dir . $archive);
    }

    public function fetch(string $archive, string $expectedSha256): ?string
    {
        $this->fetched[] = $archive;

        return $this->localPath($archive);
    }

    public function localPath(string $archive): ?string
    {
        return is_file($this->dir . $archive) ? $this->dir . $archive : null;
    }

    /** @var bool Зеркало только для чтения. */
    public $readOnly = false;

    public function put(string $source, string $archive, string $sha256, bool $force = false): array
    {
        if ($this->readOnly) {
            return ['success' => false, 'message' => 'только чтение', 'changed' => false];
        }
        if (hash_file('sha256', $source) !== $sha256) {
            return ['success' => false, 'message' => 'сумма не та', 'changed' => false];
        }
        $this->put[] = $archive;
        copy($source, $this->dir . $archive);

        return ['success' => true, 'message' => 'положено', 'changed' => true];
    }

    public function publish(string $source, string $archive, string $sha256, bool $dryRun = false): array
    {
        $this->published[] = $archive;

        return ['success' => true, 'message' => 'залит', 'changed' => true];
    }

    public function withdraw(string $archive, string $sha256): bool
    {
        $path = $this->dir . $archive;

        return is_file($path) && hash_file('sha256', $path) === $sha256 && unlink($path);
    }

    public function listArchives(): array
    {
        $found = [];
        foreach (glob($this->dir . '*.transport.zip') ?: [] as $path) {
            $found[basename($path)] = (int) filesize($path);
        }

        return $found;
    }
}
