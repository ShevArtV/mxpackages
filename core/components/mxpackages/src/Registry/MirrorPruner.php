<?php

declare(strict_types=1);

namespace MxPackages\Registry;

use MxPackages\Mirror\LocalPackageMirror;
use MxPackages\Modx\Installer;
use MxPackages\Support\Signature;

/**
 * Чистка зеркала-каталога от архивов, которых нет ни в одном реестре (`mirror-prune`).
 *
 * Зеркало бывает общим для нескольких сайтов: реестры остальных передаются
 * списком, и нечитаемый реестр останавливает чистку целиком.
 */
final class MirrorPruner
{
    /** @var LocalPackageMirror */
    private $mirror;

    /** @var LockFile */
    private $lock;

    public function __construct(LocalPackageMirror $mirror, LockFile $lock)
    {
        $this->mirror = $mirror;
        $this->lock = $lock;
    }

    /**
     * @param int                $keep сколько новейших неупомянутых версий пакета оставить
     * @param array<int, string> $also пути реестров других сайтов
     * @return array<int, array{archive: string, action: string, size: int}>
     */
    public function prune(int $keep, array $also, bool $apply): array
    {
        if ($keep < 0) {
            throw new \InvalidArgumentException('keep не может быть отрицательным');
        }
        $used = $this->used($also);

        $groups = [];
        foreach ($this->mirror->listArchives() as $archive => $size) {
            $signature = basename((string) $archive, '.transport.zip');
            if (!isset($used[$archive]) && Signature::isValid($signature)) {
                $groups[strtolower(Signature::identifier($signature))][] = [
                    'archive' => (string) $archive,
                    'version' => Installer::versionFromSignature($signature),
                    'size' => $size,
                ];
            }
        }

        $result = [];
        foreach ($groups as $items) {
            usort($items, static function (array $a, array $b): int {
                return version_compare($b['version'], $a['version']);
            });
            foreach (array_slice($items, $keep) as $item) {
                $action = !$apply ? 'к удалению' : ($this->mirror->drop($item['archive']) ? 'удалён' : 'error');
                $result[] = ['archive' => $item['archive'], 'action' => $action, 'size' => $item['size']];
            }
        }

        return $result;
    }

    /**
     * @param array<int, string> $also
     * @return array<string, bool>
     */
    private function used(array $also): array
    {
        $used = [];
        foreach (array_merge([$this->lock], array_map(static function (string $path): LockFile {
            return new LockFile($path);
        }, $also)) as $lock) {
            foreach ($lock->read() as $entry) {
                $used[(string) $entry['archive']] = true;
            }
        }

        return $used;
    }
}
