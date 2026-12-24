<?php

declare(strict_types=1);

namespace MxPackages\Modx;

/**
 * Таблица `transport_packages`: какая версия пакета стоит и из какого архива.
 *
 * Строки прежних версий в таблице остаются, поэтому «стоит» та, которую ставили
 * последней, а не старшая: после отката старшая — уже история.
 */
final class PackageTable
{
    /** Ключ в `attributes`, под которым хранится сумма установленного архива. */
    private const RECORD = 'mxpackages';

    /** @var \modX */
    private $modx;

    public function __construct(\modX $modx)
    {
        $this->modx = $modx;
    }

    /**
     * Строки пакета. Имя сравнивается регистронезависимо: на одном сайте живут
     * `SendIt` и `sendit` — разные строки одного пакета.
     *
     * @return array<int, object> modTransportPackage
     */
    public function rows(string $packageName, bool $installedOnly): array
    {
        $q = $this->modx->newQuery('transport.modTransportPackage');
        $where = [
            ['UCASE(' . $this->modx->escape('package_name') . ') = UCASE(' . $this->modx->quote($packageName) . ')'],
        ];
        if ($installedOnly) {
            $where['installed:IS NOT'] = null;
        }
        $q->where($where);

        $rows = [];
        foreach ($this->modx->getIterator('transport.modTransportPackage', $q) as $package) {
            $rows[] = $package;
        }

        return $rows;
    }

    /** Строка версии, которая стоит сейчас; null — пакет не установлен. */
    public function current(string $packageName): ?object
    {
        $current = null;
        foreach ($this->rows($packageName, true) as $package) {
            if ($current === null || self::isLater($package, $current)) {
                $current = $package;
            }
        }

        return $current;
    }

    /** Поставлена ли $package позже $other; при равной дате — старше ли она версией. */
    public static function isLater(object $package, object $other): bool
    {
        $order = strcmp((string) $package->get('installed'), (string) $other->get('installed'));

        return $order !== 0
            ? $order > 0
            : version_compare($package->getComparableVersion(), $other->getComparableVersion(), '>');
    }

    /**
     * Сумма архива, из которого пакет поставлен; null — неизвестна (ставили из
     * админки либо прежней версией mxPackages).
     */
    public static function sumOf(object $package): ?string
    {
        $attributes = $package->get('attributes');
        $record = is_array($attributes) ? ($attributes[self::RECORD] ?? null) : null;

        return is_array($record) && !empty($record['sha256'])
            && ($record['installed'] ?? null) === (string) $package->get('installed')
            ? (string) $record['sha256']
            : null;
    }

    /** Запомнить сумму архива только что поставленной версии. */
    public function record(string $signature, string $sha256): void
    {
        $package = $this->modx->getObject('transport.modTransportPackage', ['signature' => $signature]);
        if (!$package) {
            return;
        }
        $attributes = $package->get('attributes');
        $attributes = is_array($attributes) ? $attributes : [];
        $attributes[self::RECORD] = ['sha256' => $sha256, 'installed' => (string) $package->get('installed')];
        $package->set('attributes', $attributes);
        $package->save();
    }
}
