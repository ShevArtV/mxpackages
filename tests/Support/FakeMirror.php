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
    public $dropped = [];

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

    public function put(string $source, string $archive, string $sha256, bool $force = false): array
    {
        $this->put[] = $archive;
        copy($source, $this->dir . $archive);

        return ['success' => true, 'message' => 'положено', 'changed' => true];
    }

    public function publish(string $source, string $archive, string $sha256, bool $dryRun = false): array
    {
        $this->published[] = $archive;

        return ['success' => true, 'message' => 'залит', 'changed' => true];
    }

    public function drop(string $archive): string
    {
        $this->dropped[] = $archive;

        return 'снят';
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
