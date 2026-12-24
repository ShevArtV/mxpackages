<?php

declare(strict_types=1);

namespace MxPackages\Registry;

use MxPackages\Support\Signature;

/**
 * Привести сайт к реестру (`install`) и переставить пакет заново (`reinstall`).
 * Ставит только из зеркала, со сверкой sha256.
 */
class LockInstaller
{
    /** @var Workspace */
    private $ws;

    public function __construct(Workspace $ws)
    {
        $this->ws = $ws;
    }

    /**
     * Пакет не трогается, если стоит не ниже нужного. $downgrade снимает эту
     * защиту — нужен для отката: после `git revert` реестра обычный install
     * ничего бы не сделал. Та же версия, поставленная из другого архива,
     * ставится заново. После прерванной установки версия реестра ставится всегда:
     * тому, что записано в базе, верить нельзя.
     *
     * Идём проходами и повторяем неудачные установки, пока на проходе есть хоть
     * один успех: зависимости объявляют не все пакеты, и упавшая из-за
     * отсутствующей зависимости установка встанет на следующем круге.
     *
     * @return array<int, array{package: string, action: string, message: string}>
     */
    public function install(bool $dryRun = false, bool $downgrade = false): array
    {
        $pending = $this->ws->lock()->read();
        $result = [];
        $failures = [];

        do {
            $progress = false;
            foreach ($pending as $name => $entry) {
                $name = (string) $name;
                [$action, $message] = $this->decide($name, $entry, $downgrade);

                if ($action !== 'skip' && !$dryRun) {
                    $installed = $this->installEntry($entry);
                    if (!$installed['success']) {
                        $failures[$name] = $installed['message'];
                        continue;
                    }
                    $message = $installed['message'];
                    $progress = true;
                }

                $result[] = ['package' => $name, 'action' => $action, 'message' => $message];
                unset($pending[$name], $failures[$name]);
            }
        } while ($progress && $pending);

        foreach (array_keys($pending) as $name) {
            $result[] = ['package' => (string) $name, 'action' => 'error', 'message' => $failures[(string) $name] ?? 'не установлен'];
        }

        return $result;
    }

    /**
     * Что делать с пакетом.
     *
     * @param array<string, mixed> $entry
     * @return array{0: string, 1: string} действие и пояснение
     */
    private function decide(string $name, array $entry, bool $downgrade): array
    {
        $wanted = (string) $entry['version'];
        $interrupted = $this->ws->installer()->pending()->of(Signature::identifier((string) $entry['signature']));
        if ($interrupted !== null) {
            return ['repair', "план: {$wanted} — установка или удаление {$interrupted} прервано"];
        }
        $installed = $this->ws->installer()->installedVersion($name);
        if ($installed === null) {
            return ['install', "план: {$wanted}"];
        }

        $order = version_compare($installed, $wanted);
        if ($order < 0) {
            return ['upgrade', "план: {$wanted}"];
        }
        if ($order > 0) {
            return $downgrade ? ['downgrade', "план: {$wanted}"] : ['skip', "стоит {$installed}"];
        }

        $sum = $this->ws->installer()->installedSha256($name);

        return $sum !== null && $sum !== ($entry['sha256'] ?? '')
            ? ['rebuild', "план: {$wanted} — стоит та же версия из другого архива"]
            : ['skip', "стоит {$installed}"];
    }

    /**
     * @param array<string, mixed> $entry
     * @return array{success: bool, message: string}
     */
    private function installEntry(array $entry): array
    {
        try {
            $archive = $this->ws->fetchVerified($entry);
        } catch (\RuntimeException $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
        if ($archive['path'] === null) {
            return ['success' => false, 'message' => $archive['error']];
        }

        return $this->ws->installer()->installArchive(
            (string) $entry['signature'],
            $archive['path'],
            $this->ws->providers()->idOf((string) ($entry['origin'] ?? '')),
            (string) $entry['sha256']
        );
    }

    /**
     * Поставить пакет заново, даже если версия уже стоит: база считает пакет
     * установленным, а файлов нет (откат выкладки, `rsync --delete`, порча диска).
     * Ядро выполнит сценарий upgrade — разложит файлы и прогонит резолверы.
     *
     * @return array{success: bool, message: string}
     */
    public function reinstall(string $name, bool $dryRun = false): array
    {
        $lock = $this->ws->lock()->read();
        $key = LockFile::keyOf($lock, $name);
        if ($key === null) {
            return ['success' => false, 'message' => "пакета {$name} нет в реестре"];
        }
        $entry = $lock[$key];

        $installed = $this->ws->installer()->installedVersion($key);
        $was = $installed === null ? 'в базе не значится' : "стоит {$installed}";

        if ($dryRun) {
            return ['success' => true, 'message' => "{$entry['signature']} будет установлен заново из зеркала ({$was})"];
        }

        return $this->installEntry($entry);
    }
}
