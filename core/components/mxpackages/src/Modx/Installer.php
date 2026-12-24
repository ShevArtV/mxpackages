<?php

declare(strict_types=1);

namespace MxPackages\Modx;

use MxPackages\Log\Logger;
use MxPackages\Support\Files;
use MxPackages\Support\Signature;

/**
 * Низкоуровневые операции с transport-пакетами MODX: поставить готовый архив,
 * снести пакет, прочитать установленные версии.
 *
 * ⚠️ Установка идёт через процессоры `workspace/packages/*`, а не через
 * `newObject('transport.modTransportPackage')`: на MODX 2 в CLI ручное создание
 * объекта падает с `Class 'modTransportPackage_mysql' not found`. Процессорам
 * нужен пользователь с правом `packages` — вызывающий выставляет `$modx->user`.
 */
class Installer
{
    /** @var \modX */
    protected $modx;

    /** @var Logger */
    private $logger;

    /** @var array<int, callable> */
    private $afterInstall;

    /**
     * @param array<int, callable> $afterInstall `function (\modX $modx, string $signature): string`
     */
    public function __construct(\modX $modx, Logger $logger, array $afterInstall = [])
    {
        $this->modx = $modx;
        $this->logger = $logger;
        $this->afterInstall = $afterInstall;
    }

    /**
     * Снять пакеты по именам.
     *
     * ⚠️ Порядок процессоров важен. `version/remove` сносит строку, zip и
     * распаковку, но **элементы пакета оставляет на месте**. Снимает элементы
     * только `uninstall`, и ему нужен ещё не удалённый архив, поэтому сначала
     * uninstall, потом version/remove.
     *
     * Снимается самая старшая установленная версия — так же поступает админка:
     * uninstall исторических версий снёс бы элементы, которыми владеет актуальная.
     * Записи и архивы убираются у всех версий.
     *
     * @param array<int, string> $packages Имена пакетов (package_name).
     * @return array<string, string> имя пакета => результат
     */
    public function uninstall(array $packages): array
    {
        $output = [];
        foreach ($packages as $packageName) {
            $newest = null;
            foreach ($this->installedRows($packageName) as $package) {
                if ($newest === null || version_compare($package->getComparableVersion(), $newest->getComparableVersion(), '>')) {
                    $newest = $package;
                }
            }
            if ($newest === null) {
                $output[$packageName] = 'не установлен';
                continue;
            }

            $signature = (string) $newest->get('signature');
            $res = $this->modx->runProcessor('workspace/packages/uninstall', ['signature' => $signature]);
            if ($res->isError()) {
                $output[$packageName] = "не удалось снять {$signature}: " . $res->getMessage();
                $this->logger->error("Не удалось снять {$signature}: " . $res->getMessage());
                continue;
            }

            $removed = 0;
            foreach ($this->rows($packageName, false) as $package) {
                $res = $this->modx->runProcessor('workspace/packages/version/remove', [
                    'signature' => $package->get('signature'),
                ]);
                if (!$res->isError()) {
                    $removed++;
                }
            }

            $output[$packageName] = "снят ({$signature}), удалено версий: {$removed}";
            $this->logger->info("Пакет {$packageName} снят ({$signature})");
        }

        return $output;
    }

    /**
     * Версия пакета, установленная сейчас (максимальная среди установленных строк).
     *
     * Имя сравнивается регистронезависимо: на одном сайте живут `SendIt` и
     * `sendit` — разные строки одного пакета.
     *
     * @return string|null Сравнимая версия («2.8.5-pl») либо null, если не стоит.
     */
    public function installedVersion(string $packageName): ?string
    {
        $latest = null;
        foreach ($this->installedRows($packageName) as $package) {
            $version = $package->getComparableVersion();
            if ($latest === null || version_compare($version, $latest, '>')) {
                $latest = $version;
            }
        }

        return $latest;
    }

    /**
     * @return array<int, object> modTransportPackage, все установленные версии
     */
    public function installedRows(string $packageName): array
    {
        return $this->rows($packageName, true);
    }

    /**
     * Поставить пакет из готового архива.
     *
     * Архив копируется в `core/packages/`, регистрируется процессором scanlocal
     * (он пропускает уже известные signature) и ставится процессором install.
     *
     * @param string $signature   Signature без `.transport.zip`.
     * @param string $archivePath Путь к архиву-источнику.
     * @param int    $providerId  Провайдер пакета (0 — нет). scanlocal регистрирует
     *                            архив с provider=0, а шифрованные пакеты modstore
     *                            берут ключ расшифровки у провайдера записи — без него
     *                            установка падает «Vehicle … failed to install».
     * @param string $sha256      Ожидаемая сумма: сверяется копия, из которой ставим.
     * @return array{success: bool, message: string}
     */
    public function installArchive(string $signature, string $archivePath, int $providerId = 0, string $sha256 = ''): array
    {
        try {
            $this->placeArchive(Signature::assert($signature), $archivePath, $sha256);
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            return $this->failed($signature, $e->getMessage());
        }

        $criteria = ['signature' => $signature];
        if (!$this->modx->getObject('transport.modTransportPackage', $criteria)) {
            $scan = $this->modx->runProcessor('workspace/packages/scanlocal');
            if ($scan->isError()) {
                return $this->failed($signature, 'scanlocal: ' . $scan->getMessage());
            }
        }
        $package = $this->modx->getObject('transport.modTransportPackage', $criteria);
        if (!$package) {
            return $this->failed($signature, "scanlocal не зарегистрировал {$signature}");
        }
        $package->set('source', Signature::archive($signature));
        if ($providerId > 0) {
            $package->set('provider', $providerId);
        }
        $package->save();

        $missing = $this->missingDependencies($package);
        if ($missing !== '') {
            return $this->failed($signature, "не хватает зависимостей: {$missing}. Добавьте их в реестр командой add и повторите");
        }

        $journal = [];
        $target = $this->modx->setLogTarget(['target' => 'ARRAY_EXTENDED', 'options' => ['var' => &$journal]]);
        try {
            $res = $this->modx->runProcessor('workspace/packages/install', $criteria);
        } finally {
            $this->modx->setLogTarget($target);
        }
        $warnings = $this->replayErrors($journal);
        if ($res->isError()) {
            return $this->failed($signature, ($res->getMessage() ?: 'установка не удалась') . $warnings);
        }

        $this->logger->info("Установлен {$signature}");

        return ['success' => true, 'message' => "{$signature} установлен{$warnings}" . $this->runAfterInstall($signature)];
    }

    /**
     * Положить архив в core/packages/ и убрать прежнюю распаковку.
     *
     * Сверяется именно копия: источник мог смениться между проверкой и копированием.
     * Распаковка удаляется всегда: ядро разворачивает zip, только если каталога
     * ещё нет, и иначе поставило бы то, что в нём лежит.
     */
    private function placeArchive(string $signature, string $archivePath, string $sha256): void
    {
        if (!is_readable($archivePath)) {
            throw new \RuntimeException("архив недоступен: {$archivePath}");
        }
        $target = $this->packagesPath() . Signature::archive($signature);
        $copy = Files::copyBeside($archivePath, $target);
        if ($copy === null) {
            throw new \RuntimeException("не удалось скопировать архив в {$this->packagesPath()}");
        }
        if ($sha256 !== '' && !hash_equals($sha256, (string) hash_file('sha256', $copy))) {
            @unlink($copy);
            throw new \RuntimeException("sha256 архива {$signature} не совпал с ожидаемым — не ставлю");
        }

        $unpacked = $this->packagesPath() . $signature;
        Files::removeTree($unpacked, $this->packagesPath());
        clearstatcache();
        if (file_exists($unpacked) || is_link($unpacked)) {
            @unlink($copy);
            throw new \RuntimeException("не удалось удалить прежнюю распаковку {$unpacked} — проверьте права");
        }
        if (!@rename($copy, $target)) {
            @unlink($copy);
            throw new \RuntimeException("не удалось записать {$target}");
        }
    }

    /**
     * Неудовлетворённые зависимости строкой. Проверяются до установки: ядро иначе
     * само скачивает их у провайдера, мимо реестра и зеркала.
     */
    private function missingDependencies($package): string
    {
        if (!$package->getTransport()) {
            return ''; // битый архив — об этом скажет процессор установки
        }
        $attributes = $package->get('attributes');
        $requires = is_array($attributes) && isset($attributes['requires']) && is_array($attributes['requires'])
            ? $attributes['requires']
            : [];
        $missing = [];
        foreach ($package->checkDependencies($requires) as $name => $constraint) {
            $missing[] = "{$name} {$constraint}";
        }

        return implode(', ', $missing);
    }

    /**
     * Ошибки, которые MODX записал за время установки: вернуть в журнал и показать.
     *
     * @param array<int, array<string, mixed>> $journal
     */
    private function replayErrors(array $journal): string
    {
        $errors = [];
        foreach ($journal as $record) {
            if (($record['level'] ?? '') === 'ERROR') {
                $errors[] = trim(strip_tags((string) ($record['msg'] ?? '')));
            }
        }
        foreach ($errors as $error) {
            $this->logger->error($error);
        }

        return $errors === [] ? '' : '; ⚠️ ошибок в журнале MODX за установку: ' . count($errors)
            . ' (' . implode(' | ', array_slice(array_unique($errors), 0, 3)) . ')';
    }

    /**
     * @return array{success: bool, message: string}
     */
    private function failed(string $signature, string $message): array
    {
        $this->logger->error("Не удалось установить {$signature}: {$message}");

        return ['success' => false, 'message' => $message];
    }

    /**
     * Обработчики проекта после установки (например, приведение кодировки таблиц).
     *
     * Сбой обработчика не отменяет установку: пакет уже поставлен. Ошибка уходит
     * в журнал и в сообщение вызывающему.
     */
    private function runAfterInstall(string $signature): string
    {
        $notes = '';
        foreach ($this->afterInstall as $hook) {
            try {
                $note = (string) $hook($this->modx, $signature);
            } catch (\Throwable $e) {
                $this->logger->error("Обработчик after_install упал на {$signature}: " . $e->getMessage());
                $note = '⚠️ after_install: ' . $e->getMessage();
            }
            if ($note !== '') {
                $notes .= '; ' . $note;
            }
        }

        return $notes;
    }

    /**
     * Сравнимая версия из signature: `sendit-2.8.5-pl` → `2.8.5-pl`.
     *
     * Повторяет modTransportPackage::getComparableVersion(), но работает со
     * строкой — нужно для архивов, ещё не зарегистрированных в БД.
     */
    public static function versionFromSignature(string $signature): string
    {
        $parts = explode('-', $signature);
        array_shift($parts);

        return str_replace('-ga', '-pl', implode('-', $parts));
    }

    /** Идентификатор из signature: `sendit-2.8.5-pl` → `sendit`. */
    public static function identifierFromSignature(string $signature): string
    {
        $parts = explode('-', $signature);

        return (string) array_shift($parts);
    }

    public function packagesPath(): string
    {
        return $this->modx->getOption('core_path') . 'packages/';
    }

    /**
     * @return array<int, object> modTransportPackage
     */
    private function rows(string $packageName, bool $installedOnly): array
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
}
