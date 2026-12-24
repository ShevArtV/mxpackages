<?php

declare(strict_types=1);

namespace MxPackages\Registry;

use MxPackages\Modx\PackageTable;

/**
 * Что стоит на сайте по таблице `transport_packages`.
 */
class InstalledState
{
    /** @var \modX */
    private $modx;

    public function __construct(\modX $modx)
    {
        $this->modx = $modx;
    }

    /**
     * Строки прежних версий в таблице остаются; какая из них стоит — решает
     * PackageTable. Имя сравнивается без учёта регистра. `first_installed` — дата
     * первой установки, по ней порядок в lock. `sha256` — сумма архива, из
     * которого пакет поставлен; null — неизвестна.
     *
     * @return array<string, array{name: string, signature: string, version: string, provider: int, sha256: string|null, first_installed: string, requires: array<int, string>}>
     */
    public function packages(): array
    {
        $q = $this->modx->newQuery('transport.modTransportPackage');
        $q->where(['installed:IS NOT' => null]);

        $current = [];
        $first = [];
        foreach ($this->modx->getIterator('transport.modTransportPackage', $q) as $package) {
            $key = strtolower((string) $package->get('package_name'));
            $installed = (string) $package->get('installed');
            if (!isset($first[$key]) || $installed < $first[$key]) {
                $first[$key] = $installed;
            }
            if (!isset($current[$key]) || PackageTable::isLater($package, $current[$key])) {
                $current[$key] = $package;
            }
        }

        $state = [];
        foreach ($current as $key => $package) {
            $state[$key] = [
                'name' => (string) $package->get('package_name'),
                'signature' => (string) $package->get('signature'),
                'version' => $package->getComparableVersion(),
                'provider' => (int) $package->get('provider'),
                'sha256' => PackageTable::sumOf($package),
                'first_installed' => $first[$key],
                'requires' => self::requiresOf($package),
            ];
        }

        uasort($state, static function (array $a, array $b): int {
            return strcmp($a['first_installed'], $b['first_installed']);
        });

        return $state;
    }

    /**
     * Зависимости пакета из его атрибутов — только другие пакеты: `php` и
     * `modx` — платформенные ограничения, к порядку установки не относятся.
     *
     * @param object $package modTransportPackage
     * @return array<int, string>
     */
    public static function requiresOf($package): array
    {
        $attributes = $package->get('attributes');
        if (!is_array($attributes) || empty($attributes['requires']) || !is_array($attributes['requires'])) {
            return [];
        }
        $requires = [];
        foreach (array_keys($attributes['requires']) as $dependency) {
            $dependency = strtolower((string) $dependency);
            if ($dependency !== 'php' && $dependency !== 'modx') {
                $requires[] = $dependency;
            }
        }

        return $requires;
    }
}
