<?php

declare(strict_types=1);

namespace MxPackages\Modx;

use MxPackages\Log\Logger;
use MxPackages\Support\Signature;
use MxPackages\Support\Unfinished;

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

    /** @var PackageTable */
    private $table;

    /** @var PendingInstalls */
    private $pending;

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
        $this->table = new PackageTable($modx);
        $this->pending = new PendingInstalls($this->packagesPath());
        $this->logger = $logger;
        $this->afterInstall = $afterInstall;
    }

    /** Отметки о прерванных установках. */
    public function pending(): PendingInstalls
    {
        return $this->pending;
    }

    /**
     * Снять пакеты по именам.
     *
     * ⚠️ Порядок процессоров важен. `version/remove` сносит строку, zip и
     * распаковку, но **элементы пакета оставляет на месте**. Снимает элементы
     * только `uninstall`, и ему нужен ещё не удалённый архив, поэтому сначала
     * uninstall, потом version/remove.
     *
     * Снимается версия, которая стоит сейчас:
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
            try {
                $output[$packageName] = $this->uninstallOne($packageName);
            } catch (\RuntimeException $e) {
                $output[$packageName] = 'не удалось снять: ' . $e->getMessage();
                $this->logger->error("Не удалось снять {$packageName}: " . $e->getMessage());
            }
        }

        return $output;
    }

    /** Снять один пакет. Сбой посреди удаления оставляет ту же отметку, что и сбой установки. */
    private function uninstallOne(string $packageName): string
    {
        $signature = $this->signatureToRemove($packageName);
        if ($signature === null) {
            return 'не установлен';
        }

        $this->pending->begin($signature);
        $step = Unfinished::begin(static function () use ($signature): string {
            return "удаление {$signature} оборвалось: процесс завершился внутри пакета. Повторите команду";
        });
        try {
            $this->refreshPlugins();
            $res = $this->modx->runProcessor('workspace/packages/uninstall', ['signature' => $signature]);
            if ($res->isError()) {
                throw new \RuntimeException("{$signature}: " . $res->getMessage());
            }

            $removed = 0;
            foreach ($this->table->rows($packageName, false) as $package) {
                $res = $this->modx->runProcessor('workspace/packages/version/remove', [
                    'signature' => $package->get('signature'),
                ]);
                if (!$res->isError()) {
                    $removed++;
                }
            }
            $this->pending->finish($signature);
        } finally {
            Unfinished::end($step);
        }
        $this->logger->info("Пакет {$packageName} снят ({$signature})");

        return "снят ({$signature}), удалено версий: {$removed}";
    }

    /**
     * Какую версию снимать: ту, чья установка прервана, — её элементы легли
     * последними, — иначе текущую.
     */
    private function signatureToRemove(string $packageName): ?string
    {
        foreach ($this->table->rows($packageName, false) as $package) {
            $signature = (string) $package->get('signature');
            if ($this->pending->of(Signature::identifier($signature)) === $signature) {
                return $signature;
            }
        }
        $current = $this->table->current($packageName);

        return $current === null ? null : (string) $current->get('signature');
    }

    /**
     * Версия пакета, которая стоит сейчас.
     *
     * @return string|null Сравнимая версия («2.8.5-pl») либо null, если не стоит.
     */
    public function installedVersion(string $packageName): ?string
    {
        $current = $this->table->current($packageName);

        return $current === null ? null : $current->getComparableVersion();
    }

    /** Сумма архива, из которого пакет поставлен; null — неизвестна. */
    public function installedSha256(string $packageName): ?string
    {
        $current = $this->table->current($packageName);

        return $current === null ? null : PackageTable::sumOf($current);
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
     *                            Без неё — отказ.
     * @return array{success: bool, message: string}
     */
    public function installArchive(string $signature, string $archivePath, int $providerId = 0, string $sha256 = ''): array
    {
        try {
            Signature::assert($signature);
            if ($sha256 === '') {
                throw new \RuntimeException('не задана ожидаемая сумма архива — ставить нельзя');
            }
            $before = $this->pending->begin($signature);
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            return $this->failed($signature, $e->getMessage());
        }

        $step = Unfinished::begin(static function () use ($signature): string {
            return "установка {$signature} оборвалась: процесс завершился внутри пакета. Повторите install --apply";
        });
        try {
            $refusal = $this->prepare($signature, $archivePath, $providerId, $sha256);
            if ($refusal !== null) {
                $this->pending->restore($signature, $before);

                return $this->failed($signature, $refusal);
            }

            return $this->process($signature, $sha256);
        } catch (\Throwable $e) {
            return $this->failed($signature, $e->getMessage());
        } finally {
            Unfinished::end($step);
        }
    }

    /** Положить и зарегистрировать архив; строка — почему ставить нельзя. */
    private function prepare(string $signature, string $archivePath, int $providerId, string $sha256): ?string
    {
        try {
            ArchivePlacer::place($signature, $archivePath, $sha256, $this->packagesPath());
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }

        $criteria = ['signature' => $signature];
        if (!$this->modx->getObject('transport.modTransportPackage', $criteria)) {
            $scan = $this->modx->runProcessor('workspace/packages/scanlocal');
            if ($scan->isError()) {
                return 'scanlocal: ' . $scan->getMessage();
            }
        }
        $package = $this->modx->getObject('transport.modTransportPackage', $criteria);
        if (!$package) {
            return "scanlocal не зарегистрировал {$signature}";
        }
        $package->set('source', Signature::archive($signature));
        if ($providerId > 0) {
            $package->set('provider', $providerId);
        }
        $package->save();

        $missing = $this->missingDependencies($package);

        return $missing === ''
            ? null
            : "не хватает зависимостей: {$missing}. Добавьте их в реестр командой add и повторите";
    }

    /**
     * Поставить подготовленный пакет и запомнить результат. Отметка о прерванной
     * установке снимается последней: при любом сбое до этого она остаётся.
     *
     * @return array{success: bool, message: string}
     */
    private function process(string $signature, string $sha256): array
    {
        $journal = new InstallJournal();
        $this->refreshPlugins();
        try {
            $res = $journal->capture($this->modx, function () use ($signature) {
                return $this->modx->runProcessor('workspace/packages/install', ['signature' => $signature]);
            });
        } finally {
            foreach ($journal->errors() as $error) {
                $this->logger->error($error);
            }
        }
        if ($res->isError()) {
            return $this->failed($signature, ($res->getMessage() ?: 'установка не удалась') . $journal->summary());
        }
        if ($journal->resolverFailed()) {
            return $this->failed($signature, 'резолвер пакета завершился неуспешно, установка не закончена' . $journal->summary());
        }

        $this->table->record($signature, $sha256);
        $notes = $this->runAfterInstall($signature);
        $this->pending->finish($signature);
        $this->logger->info("Установлен {$signature}");

        return ['success' => true, 'message' => "{$signature} установлен{$journal->summary()}{$notes}"];
    }

    /**
     * Дальше ядро берёт плагины из базы, а не из памяти процесса. Иначе OnCacheUpdate,
     * которое ядро зовёт сразу после сброса кэша, заново записывает в
     * core/cache/includes/ прежний код плагина. Обнулять pluginCache нельзя — см. LivePlugins.
     */
    private function refreshPlugins(): void
    {
        // @phpstan-ignore assign.propertyType (ядру нужны только isset и чтение по id)
        $this->modx->pluginCache = new LivePlugins($this->modx);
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

    public function packagesPath(): string
    {
        return $this->modx->getOption('core_path') . 'packages/';
    }
}
