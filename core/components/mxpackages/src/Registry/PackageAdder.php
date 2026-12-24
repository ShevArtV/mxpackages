<?php

declare(strict_types=1);

namespace MxPackages\Registry;

use MxPackages\Modx\Installer;
use MxPackages\Modx\ProviderClient;
use MxPackages\Support\Signature;
use MxPackages\Support\TempDir;
use MxPackages\Support\Unfinished;

/**
 * Ввести пакет в реестр или поднять его версию (`add`, `update`).
 * Единственный легальный способ завести пакет на сайт.
 */
class PackageAdder
{
    /** @var Workspace */
    private $ws;

    /** @var bool */
    private $confirmSum;

    /**
     * @param bool $confirmSum Ставить от провайдера только с подтверждённой суммой (`--sha256`).
     */
    public function __construct(Workspace $ws, bool $confirmSum = true)
    {
        $this->ws = $ws;
        $this->confirmSum = $confirmSum;
    }

    /**
     * Получить архив, сверить, положить в зеркало, поставить, записать в реестр.
     *
     * ⚠️ Без $apply метод доходит до «известно, что именно встанет» и
     * останавливается, не трогая ни сайт, ни зеркало, ни реестр. Провайдера
     * сухой прогон всё же спрашивает и архив скачивает во временный каталог —
     * иначе версию и сумму не назвать.
     *
     * @param string|null $origin     Имя провайдера | file; null — взять из реестра.
     * @param string|null $version    Нужная версия; null — самая свежая у провайдера.
     * @param string|null $file       Путь к архиву для origin=file.
     * @param string|null $sha256     Ожидаемая сумма архива.
     * @param string|null $identifier Идентификатор пакета, если он не равен имени.
     * @return array{success: bool, message: string, version: string|null}
     */
    public function add(
        string $name,
        ?string $origin = null,
        ?string $version = null,
        ?string $file = null,
        bool $apply = false,
        bool $force = false,
        ?string $sha256 = null,
        ?string $identifier = null
    ): array {
        $temporary = new TempDir();
        try {
            Signature::assertName($name);
            if ($sha256 !== null && !preg_match('/^[0-9a-f]{64}\z/i', $sha256)) {
                return self::fail('--sha256 — это 64 шестнадцатеричных знака');
            }
            $lock = $this->ws->lock()->readOrEmpty();
            $previousKey = LockFile::keyOf($lock, $name);
            $previous = $previousKey !== null ? $lock[$previousKey] : [];
            $origin = $origin ?: ($previous['origin'] ?? null);
            if ($origin === null) {
                return self::fail('не задан источник: --source=<имя провайдера>|file');
            }

            // Идентификатор известного пакета берётся из реестра: сменить его обновлением нельзя.
            $known = !empty($previous['signature']) ? Signature::identifier((string) $previous['signature']) : null;
            if ($known !== null && $identifier !== null && strcasecmp($known, $identifier) !== 0) {
                return self::fail("в реестре пакет {$name} — это {$known}, а не {$identifier}");
            }
            $expected = $known ?? $identifier ?? $name;

            $candidate = $this->obtain($name, $origin, $version, $file, $expected, $temporary);
            $refusal = $this->refusal($candidate, $previous, $sha256, $force)
                ?? ($force ? null : $this->installedOtherwise($name, $candidate, $previous));
            if ($refusal === null && $apply && $sha256 === null && $this->confirmSum && $origin !== ProviderClient::ORIGIN_FILE) {
                $refusal = "подтвердите архив {$candidate['signature']} с {$candidate['location']}: сверьте сумму и повторите с --sha256={$candidate['sha256']}";
            }
            if ($refusal !== null) {
                return self::fail($refusal);
            }

            if (!$apply) {
                return self::plan($candidate, $previous, $origin);
            }

            return $this->install($name, $candidate, $lock, $previousKey, $origin, $force);
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            return self::fail($e->getMessage());
        } finally {
            $temporary->remove();
        }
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
            $providers = $this->ws->providers();
            $identifier = Signature::identifier((string) $entry['signature']);
            $found = $providers->find((string) $name, null, (string) $entry['origin'], $identifier);
            if (!$found) {
                $rows[] = $row + ['available' => 'не проверено: ' . $providers->lastError()];
                continue;
            }
            if (version_compare($found['version'], (string) $entry['version'], '>')) {
                $rows[] = $row + ['available' => $found['version']];
            }
        }

        return $rows;
    }

    /**
     * Архив во временном каталоге: дальше работаем только с этой копией.
     *
     * @return array{signature: string, version: string, path: string, location: string, sha256: string}
     */
    private function obtain(
        string $name,
        string $origin,
        ?string $version,
        ?string $file,
        string $expected,
        TempDir $temporary
    ): array {
        if ($origin === ProviderClient::ORIGIN_FILE) {
            if (!$file) {
                throw new \RuntimeException('для --source=file нужен --file=<путь к transport.zip>');
            }
            $signature = Signature::fromArchive(basename($file));
            $path = $temporary->path(Signature::archive($signature));
            if (!is_file($file) || !@copy($file, $path)) {
                throw new \RuntimeException("архив недоступен: {$file}");
            }
            $found = [
                'signature' => $signature,
                'version' => Installer::versionFromSignature($signature),
                'path' => $path,
                'location' => $file,
            ];
        } else {
            $providers = $this->ws->providers();
            $found = $providers->fetch($name, $version, $origin, $temporary->path(), $expected);
            if (!$found) {
                throw new \RuntimeException($providers->lastError());
            }
        }

        $actual = Signature::identifier($found['signature']);
        if (strcasecmp($actual, $expected) !== 0) {
            throw new \RuntimeException("архив {$found['signature']} — это пакет {$actual}, а не {$expected}");
        }
        if ($version !== null && $found['version'] !== $version) {
            throw new \RuntimeException("в архиве версия {$found['version']}, а запрошена {$version}");
        }

        return $found + ['sha256' => (string) hash_file('sha256', $found['path'])];
    }

    /**
     * Почему этот архив ставить нельзя; null — можно.
     *
     * @param array<string, string> $candidate
     * @param array<string, mixed>  $previous Прежняя запись реестра.
     */
    private function refusal(array $candidate, array $previous, ?string $sha256, bool $force): ?string
    {
        if ($sha256 !== null && !hash_equals(strtolower($sha256), $candidate['sha256'])) {
            return "сумма архива {$candidate['signature']} — {$candidate['sha256']}, а ожидалась {$sha256}";
        }
        $recorded = (string) ($previous['sha256'] ?? '');
        if (!$force && $recorded !== '' && ($previous['signature'] ?? '') === $candidate['signature']
            && $recorded !== $candidate['sha256']) {
            return "{$candidate['signature']} уже в реестре с другой суммой ({$recorded}, у этого архива {$candidate['sha256']})."
                . ' Если сборка переиздана намеренно, повторите с --force';
        }

        return null;
    }

    /**
     * Стоит ли эта же версия из другого архива, когда сверить с реестром нечего.
     *
     * @param array<string, string> $candidate
     * @param array<string, mixed>  $previous
     */
    private function installedOtherwise(string $name, array $candidate, array $previous): ?string
    {
        $installer = $this->ws->installer();
        $sum = $installer->installedSha256($name);
        if (($previous['signature'] ?? '') === $candidate['signature'] || $sum === null || $sum === $candidate['sha256']
            || $installer->installedVersion($name) !== Installer::versionFromSignature($candidate['signature'])) {
            return null;
        }

        return "{$candidate['signature']} уже стоит из другого архива ({$sum}, у этого {$candidate['sha256']})."
            . ' Если сборка переиздана намеренно, повторите с --force';
    }

    /**
     * Зеркало раньше установки, реестр последним: сбой на любом шаге не оставляет
     * ни реестра без архива, ни установленного пакета, которого нет в зеркале.
     *
     * @param array<string, string>               $candidate
     * @param array<string, array<string, mixed>> $lock
     * @return array{success: bool, message: string, version: string|null}
     */
    private function install(
        string $name,
        array $candidate,
        array $lock,
        ?string $previousKey,
        string $origin,
        bool $force
    ): array {
        $signature = $candidate['signature'];
        $archive = Signature::archive($signature);
        $deposit = new MirrorDeposit($this->ws->mirror(), $archive, $candidate['sha256']);
        $published = $deposit->put($candidate['path'], $force);
        if (!$published['success']) {
            return self::fail("архив не попал в зеркало: {$published['message']}. Пакет не ставился, реестр не менялся");
        }

        $step = Unfinished::begin([$deposit, 'rollback']);
        try {
            $installed = $this->ws->installer()->installArchive(
                $signature,
                $candidate['path'],
                $this->ws->providers()->idOf($origin),
                $candidate['sha256']
            );
        } finally {
            Unfinished::end($step);
        }
        if (!$installed['success']) {
            $left = $deposit->rollback();

            return self::fail($installed['message'] . '. Реестр не менялся' . ($left === '' ? '' : ". {$left}"));
        }

        // Имя из БД: провайдер и имя файла могут отличаться регистром от package_name.
        $package = $this->ws->modx()->getObject('transport.modTransportPackage', ['signature' => $signature]);
        $actualName = $package ? (string) $package->get('package_name') : $name;
        $requires = $previousKey !== null ? ($lock[$previousKey]['requires'] ?? []) : [];
        if ($previousKey !== null && $previousKey !== $actualName) {
            unset($lock[$previousKey]);
        }
        $lock[$actualName] = [
            'version' => $candidate['version'],
            'signature' => $signature,
            'origin' => $origin,
            'archive' => $archive,
            'sha256' => $candidate['sha256'],
            'size' => filesize($candidate['path']),
            'requires' => $package ? InstalledState::requiresOf($package) : $requires,
        ];
        $this->ws->lock()->write(LockFile::sortByDependencies($lock));

        return [
            'success' => true,
            'message' => "{$actualName}: {$installed['message']}, записан в реестр",
            'version' => $candidate['version'],
        ];
    }

    /**
     * @param array<string, string> $candidate
     * @param array<string, mixed>  $previous
     * @return array{success: bool, message: string, version: string|null}
     */
    private static function plan(array $candidate, array $previous, string $origin): array
    {
        $was = !empty($previous['signature'])
            ? " (сейчас в реестре: {$previous['signature']})"
            : ' (в реестре пакета нет)';

        return [
            'success' => true,
            'message' => "будет установлен {$candidate['signature']} из {$origin}{$was}; архив уедет в зеркало, реестр обновится\n"
                . "  адрес:  {$candidate['location']}\n"
                . "  sha256: {$candidate['sha256']}\n"
                . "  установка: --version={$candidate['version']} --sha256={$candidate['sha256']} --apply",
            'version' => $candidate['version'],
        ];
    }

    /**
     * @return array{success: bool, message: string, version: null}
     */
    private static function fail(string $message): array
    {
        return ['success' => false, 'message' => $message, 'version' => null];
    }
}
