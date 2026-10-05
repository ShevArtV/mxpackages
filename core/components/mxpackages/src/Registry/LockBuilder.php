<?php

declare(strict_types=1);

namespace MxPackages\Registry;

/**
 * Пересборка реестра по тому, что стоит на сайте (`lock`): baseline при
 * подключении сайта и аварийный инструмент.
 */
class LockBuilder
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
     * Без $force отказывается писать, если в реестре есть пакет, которого на
     * сайте нет: иначе тихо выкинет то, что добавил коллега, и на проде этот
     * пакет не поставится.
     *
     * Архив каждого пакета уходит в зеркало до записи в реестр; пакет без
     * архива в `core/packages/` пропускается с предупреждением.
     *
     * @return array{written: bool, entries: array, missing: array<int, string>, warnings: array<int, string>}
     */
    public function rebuild(bool $force = false): array
    {
        $state = $this->state->packages();
        $current = $this->ws->lock()->read();
        $warnings = [];

        $missing = [];
        foreach (array_keys($current) as $name) {
            if (!isset($state[strtolower((string) $name)])) {
                $missing[] = (string) $name;
            }
        }
        if ($missing && !$force) {
            return ['written' => false, 'entries' => [], 'missing' => $missing, 'warnings' => $warnings];
        }

        $entries = [];
        foreach ($state as $item) {
            $signature = $item['signature'];
            $archive = $signature . '.transport.zip';
            $source = $this->ws->installer()->packagesPath() . $archive;

            if (!is_readable($source)) {
                $warnings[] = "{$item['name']}: архив {$archive} не найден в core/packages/, пакет пропущен";
                continue;
            }
            $stored = $this->ws->putToMirror($source, $archive);
            if (!$stored['success']) {
                $warnings[] = "{$item['name']}: {$stored['message']}";
                continue;
            }
            $previousKey = LockFile::keyOf($current, $item['name']);
            $previous = $previousKey !== null ? $current[$previousKey] : [];
            if (!empty($previous['archive']) && $previous['archive'] !== $archive) {
                $this->ws->dropFromMirror((string) $previous['archive']);
            }

            $entries[$item['name']] = [
                'version' => $item['version'],
                'signature' => $signature,
                // Ручная правка origin (например, выбор одного из двух провайдеров
                // modstore) переживает пересборку, если версия не сменилась.
                'origin' => ($previous['signature'] ?? '') === $signature && !empty($previous['origin'])
                    ? (string) $previous['origin']
                    : $this->ws->providers()->originOf($item['provider']),
                'archive' => $archive,
                'sha256' => hash_file('sha256', $source),
                'size' => filesize($source),
                'requires' => $item['requires'],
            ];
        }

        $entries = LockFile::sortByDependencies($entries);
        $this->ws->lock()->write($entries);

        return ['written' => true, 'entries' => $entries, 'missing' => $missing, 'warnings' => $warnings];
    }
}
