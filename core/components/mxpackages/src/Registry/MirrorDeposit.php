<?php

declare(strict_types=1);

namespace MxPackages\Registry;

use MxPackages\Mirror\PackageMirrorInterface;
use MxPackages\Support\TempDir;

/**
 * Архив, положенный в зеркало до установки: не установился — зеркало
 * возвращается к прежнему виду. Чужие и прежние архивы не трогаются.
 */
final class MirrorDeposit
{
    /** @var PackageMirrorInterface */
    private $mirror;

    /** @var string */
    private $archive;

    /** @var string */
    private $sha256;

    /** @var TempDir */
    private $temporary;

    /** @var string|null Копия архива, который перезаписали. */
    private $backup;

    /** @var bool */
    private $changed = false;

    public function __construct(PackageMirrorInterface $mirror, string $archive, string $sha256)
    {
        $this->mirror = $mirror;
        $this->archive = $archive;
        $this->sha256 = $sha256;
        $this->temporary = new TempDir();
    }

    /**
     * @return array{success: bool, message: string, changed: bool}
     */
    public function put(string $source, bool $force): array
    {
        if ($force && $this->mirror->has($this->archive)) {
            $path = $this->mirror->fetch($this->archive, '');
            $backup = $this->temporary->path($this->archive);
            if ($path === null || !@copy($path, $backup)) {
                return ['success' => false, 'message' => 'не удалось сохранить копию прежнего архива', 'changed' => false];
            }
            $this->backup = $backup;
        }
        $result = $this->mirror->put($source, $this->archive, $this->sha256, $force);
        $this->changed = $result['success'] && $result['changed'];

        return $result;
    }

    /** Вернуть зеркало к прежнему виду. Непустая строка — что осталось сделать руками. */
    public function rollback(): string
    {
        if (!$this->changed) {
            return '';
        }
        $this->changed = false;
        try {
            $done = $this->backup !== null
                ? $this->mirror->put($this->backup, $this->archive, (string) hash_file('sha256', $this->backup), true)['success']
                : $this->mirror->withdraw($this->archive, $this->sha256);
        } catch (\RuntimeException $e) {
            $done = false;
        }

        return $done ? '' : "Архив {$this->archive} остался в зеркале {$this->mirror->describe()} — уберите его вручную";
    }
}
