<?php

declare(strict_types=1);

namespace MxPackages\Registry;

use MxPackages\Modx\Installer;
use MxPackages\Modx\ProviderClient;

/**
 * Ввести пакет в реестр или поднять его версию (`add`, `update`).
 * Единственный легальный способ завести пакет на сайт.
 */
class PackageAdder
{
    /** @var Workspace */
    private $ws;

    public function __construct(Workspace $ws)
    {
        $this->ws = $ws;
    }

    /**
     * Получить архив, поставить, положить в зеркало, записать в реестр.
     *
     * ⚠️ Без $apply метод доходит до «известно, что именно встанет» и
     * останавливается, не трогая ни сайт, ни зеркало, ни реестр. Провайдера
     * сухой прогон всё же спрашивает и архив скачивает во временный каталог —
     * иначе версию не назвать.
     *
     * @param string|null $origin  Имя провайдера | file; null — взять из реестра.
     * @param string|null $version Нужная версия; null — самая свежая у провайдера.
     * @param string|null $file    Путь к архиву для origin=file.
     * @return array{success: bool, message: string, version: string|null}
     */
    public function add(
        string $name,
        ?string $origin = null,
        ?string $version = null,
        ?string $file = null,
        bool $apply = false,
        bool $force = false
    ): array {
        $lock = $this->ws->lock()->read();
        $previousKey = LockFile::keyOf($lock, $name);
        $previous = $previousKey !== null ? $lock[$previousKey] : [];
        $origin = $origin ?: ($previous['origin'] ?? null);

        if ($origin === null) {
            return self::fail('не задан источник: --source=<имя провайдера>|file');
        }

        if ($origin === ProviderClient::ORIGIN_FILE) {
            if (!$file) {
                return self::fail('для --source=file нужен --file=<путь к transport.zip>');
            }
            if (!is_readable($file)) {
                return self::fail("архив недоступен: {$file}");
            }
            $signature = basename($file, '.transport.zip');
            $source = $file;
        } else {
            $fetched = $this->ws->providers()->fetch($name, $version, $origin, sys_get_temp_dir());
            if (!$fetched) {
                $wanted = $version ? " версии {$version}" : '';

                return self::fail("провайдер {$origin} не отдал пакет {$name}{$wanted}");
            }
            $signature = $fetched['signature'];
            $source = $fetched['path'];
        }

        $newVersion = Installer::versionFromSignature($signature);
        $archive = $signature . '.transport.zip';

        if (!$apply) {
            $was = !empty($previous['signature'])
                ? " (сейчас в реестре: {$previous['signature']})"
                : ' (в реестре пакета нет)';

            return [
                'success' => true,
                'message' => "будет установлен {$signature} из {$origin}{$was}; архив уедет в зеркало, реестр обновится",
                'version' => $newVersion,
            ];
        }

        $installed = $this->ws->installer()->installArchive($signature, $source, $this->ws->providers()->idOf((string) $origin));
        if (!$installed['success']) {
            return self::fail($installed['message']);
        }

        $stored = $this->ws->installer()->packagesPath() . $archive;
        $published = $this->ws->putToMirror($stored, $archive, $force);
        if (!$published['success']) {
            return [
                'success' => false,
                'message' => "пакет установлен, но в зеркало не попал: {$published['message']}."
                    . ' Реестр не обновлён — иначе он ссылался бы на архив, которого нет ни у кого, кроме этой машины',
                'version' => $newVersion,
            ];
        }
        if (!empty($previous['archive']) && $previous['archive'] !== $archive) {
            $this->ws->dropFromMirror((string) $previous['archive']);
        }

        // Имя из БД: провайдер и имя файла могут отличаться регистром от package_name.
        $package = $this->ws->modx()->getObject('transport.modTransportPackage', ['signature' => $signature]);
        $actualName = $package ? (string) $package->get('package_name') : $name;
        if ($previousKey !== null && $previousKey !== $actualName) {
            unset($lock[$previousKey]);
        }

        $lock[$actualName] = [
            'version' => $newVersion,
            'signature' => $signature,
            'origin' => $origin,
            'archive' => $archive,
            'sha256' => hash_file('sha256', $stored),
            'size' => filesize($stored),
            'requires' => $package ? InstalledState::requiresOf($package) : ($previous['requires'] ?? []),
        ];
        $this->ws->lock()->write(LockFile::sortByDependencies($lock));

        return ['success' => true, 'message' => "{$actualName} {$newVersion} установлен и записан в реестр", 'version' => $newVersion];
    }

    /**
     * Что у провайдера новее зафиксированного (`update --check`). Ничего не ставит.
     *
     * @return array<int, array{package: string, current: string, available: string}>
     */
    public function checkUpdates(): array
    {
        $rows = [];
        foreach ($this->ws->lock()->read() as $name => $entry) {
            $row = ['package' => (string) $name, 'current' => (string) $entry['version']];
            if (($entry['origin'] ?? '') === ProviderClient::ORIGIN_FILE) {
                $rows[] = $row + ['available' => 'не проверяется (origin=file)'];
                continue;
            }
            $found = $this->ws->providers()->find((string) $name, null, (string) $entry['origin']);
            if (!$found) {
                $rows[] = $row + ['available' => 'провайдер не ответил'];
                continue;
            }
            if (version_compare($found['version'], (string) $entry['version'], '>')) {
                $rows[] = $row + ['available' => $found['version']];
            }
        }

        return $rows;
    }

    /**
     * @return array{success: bool, message: string, version: null}
     */
    private static function fail(string $message): array
    {
        return ['success' => false, 'message' => $message, 'version' => null];
    }
}
