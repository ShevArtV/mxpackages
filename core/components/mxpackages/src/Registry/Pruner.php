<?php

declare(strict_types=1);

namespace MxPackages\Registry;

use MxPackages\Modx\Installer;
use MxPackages\Support\Files;

/**
 * Чистка `core/packages/` от старых версий (`prune`).
 */
class Pruner
{
    /** @var Workspace */
    private $ws;

    public function __construct(Workspace $ws)
    {
        $this->ws = $ws;
    }

    /**
     * Оставить актуальную версию плюс $keep предыдущих. Сносятся архив и
     * распаковка; версия из реестра не удаляется никогда.
     *
     * @return array<int, array{signature: string, action: string, size: int}>
     */
    public function prune(int $keep = 2, bool $apply = false): array
    {
        $dir = $this->ws->installer()->packagesPath();
        $locked = [];
        foreach ($this->ws->lock()->read() as $entry) {
            $locked[(string) $entry['signature']] = true;
        }

        $groups = [];
        foreach (glob($dir . '*.transport.zip') ?: [] as $path) {
            $signature = basename($path, '.transport.zip');
            $groups[strtolower(Installer::identifierFromSignature($signature))][] = [
                'signature' => $signature,
                'path' => $path,
                'version' => Installer::versionFromSignature($signature),
            ];
        }

        $result = [];
        foreach ($groups as $items) {
            usort($items, static function (array $a, array $b): int {
                return version_compare($b['version'], $a['version']);
            });

            foreach (array_slice($items, $keep + 1) as $item) {
                if (isset($locked[$item['signature']])) {
                    continue;
                }
                $size = (int) filesize($item['path']);
                $unpacked = $dir . $item['signature'];
                if ($apply) {
                    @unlink($item['path']);
                    $size += Files::removeTree($unpacked, $dir);
                } else {
                    $size += Files::dirSize($unpacked);
                }
                $result[] = ['signature' => $item['signature'], 'action' => $apply ? 'удалён' : 'к удалению', 'size' => $size];
            }
        }

        return $result;
    }
}
