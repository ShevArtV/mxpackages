<?php

declare(strict_types=1);

namespace MxPackages\Registry;

use MxPackages\Modx\Installer;
use MxPackages\Support\Files;
use MxPackages\Support\Signature;

/**
 * Чистка `core/packages/` от старых версий (`prune`).
 */
class Pruner
{
    /** @var Workspace */
    private $ws;

    /** @var InstalledState */
    private $state;

    public function __construct(Workspace $ws, InstalledState $state)
    {
        $this->ws = $ws;
        $this->state = $state;
    }

    /**
     * Оставить актуальную версию плюс $keep предыдущих. Сносятся архив и
     * распаковка. Не удаляются никогда: версия из реестра, установленная версия,
     * сам MODX (`core`) и файлы с непонятными именами.
     *
     * @return array<int, array{signature: string, action: string, size: int}>
     */
    public function prune(int $keep = 2, bool $apply = false): array
    {
        if ($keep < 0) {
            throw new \InvalidArgumentException('keep не может быть отрицательным');
        }
        $dir = $this->ws->installer()->packagesPath();
        $used = [];
        foreach ($this->ws->lock()->read() as $entry) {
            $used[(string) $entry['signature']] = true;
        }
        foreach ($this->state->packages() as $package) {
            $used[$package['signature']] = true;
        }

        $groups = [];
        foreach (glob($dir . '*.transport.zip') ?: [] as $path) {
            $signature = basename($path, '.transport.zip');
            $identifier = strtolower(Signature::identifier($signature));
            if ($identifier === 'core' || !Signature::isValid($signature)) {
                continue;
            }
            $groups[$identifier][] = [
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
                if (isset($used[$item['signature']])) {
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
