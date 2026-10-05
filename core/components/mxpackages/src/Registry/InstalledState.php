<?php

declare(strict_types=1);

namespace MxPackages\Registry;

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
     * Актуальная версия = максимальная среди установленных строк пакета: строки
     * исторических версий в таблице остаются. Имя сравнивается без учёта
     * регистра. `first_installed` — дата первой установки, по ней порядок в lock.
     *
     * @return array<string, array{name: string, signature: string, version: string, provider: int, first_installed: string, requires: array<int, string>}>
     */
    public function packages(): array
    {
        $q = $this->modx->newQuery('transport.modTransportPackage');
        $q->where(['installed:IS NOT' => null]);

        $state = [];
        foreach ($this->modx->getIterator('transport.modTransportPackage', $q) as $package) {
            $key = strtolower((string) $package->get('package_name'));
            $version = $package->getComparableVersion();
            $installed = (string) $package->get('installed');

            if (!isset($state[$key])) {
                $state[$key] = ['first_installed' => $installed, 'version' => ''];
            }
            if ($installed !== '' && $installed < $state[$key]['first_installed']) {
                $state[$key]['first_installed'] = $installed;
            }
            if ($state[$key]['version'] === '' || version_compare($version, $state[$key]['version'], '>')) {
                $state[$key] = [
                    'name' => (string) $package->get('package_name'),
                    'signature' => (string) $package->get('signature'),
                    'version' => $version,
                    'provider' => (int) $package->get('provider'),
                    'first_installed' => $state[$key]['first_installed'],
                    'requires' => self::requiresOf($package),
                ];
            }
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
