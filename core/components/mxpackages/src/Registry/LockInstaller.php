<?php

declare(strict_types=1);

namespace MxPackages\Registry;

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
     * ничего бы не сделал.
     *
     * Идём проходами и повторяем неудачные установки, пока на проходе есть хоть
     * один успех: зависимости объявляют не все пакеты, и упавшая из-за
     * отсутствующей зависимости установка встанет на следующем круге.
     *
     * @return array<int, array{package: string, action: string, message: string}>
     */
    public function install(bool $dryRun = false, bool $downgrade = false): array
    {
        $installer = $this->ws->installer();
        $pending = $this->ws->lock()->read();
        $result = [];
        $failures = [];

        do {
            $progress = false;
            foreach ($pending as $name => $entry) {
                $name = (string) $name;
                $installed = $installer->installedVersion($name);

                if ($installed !== null) {
                    $sameOrNewer = version_compare($installed, $entry['version'], '>=');
                    if ($sameOrNewer && !($downgrade && $installed !== $entry['version'])) {
                        $result[] = ['package' => $name, 'action' => 'skip', 'message' => "стоит {$installed}"];
                        unset($pending[$name], $failures[$name]);
                        continue;
                    }
                }

                $action = $installed === null
                    ? 'install'
                    : ($downgrade && version_compare($installed, $entry['version'], '>') ? 'downgrade' : 'upgrade');

                if ($dryRun) {
                    $result[] = ['package' => $name, 'action' => $action, 'message' => "план: {$entry['version']}"];
                    unset($pending[$name]);
                    continue;
                }

                $archive = $this->ws->fetchVerified($entry);
                if ($archive['path'] === null) {
                    $failures[$name] = $archive['error'];
                    continue;
                }

                $installResult = $installer->installArchive((string) $entry['signature'], $archive['path'], $this->ws->providers()->idOf((string) ($entry['origin'] ?? '')), (string) $entry['sha256']);
                if (!$installResult['success']) {
                    $failures[$name] = $installResult['message'];
                    continue;
                }

                $result[] = ['package' => $name, 'action' => $action, 'message' => $installResult['message']];
                unset($pending[$name], $failures[$name]);
                $progress = true;
            }
        } while ($progress && $pending);

        foreach (array_keys($pending) as $name) {
            $result[] = ['package' => (string) $name, 'action' => 'error', 'message' => $failures[(string) $name] ?? 'не установлен'];
        }

        return $result;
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

        $archive = $this->ws->fetchVerified($entry);
        if ($archive['path'] === null) {
            return ['success' => false, 'message' => $archive['error']];
        }

        return $this->ws->installer()->installArchive((string) $entry['signature'], $archive['path'], $this->ws->providers()->idOf((string) ($entry['origin'] ?? '')), (string) $entry['sha256']);
    }
}
