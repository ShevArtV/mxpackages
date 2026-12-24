<?php

declare(strict_types=1);

namespace MxPackages\Registry;

/**
 * Приведение зеркала и его локального кэша к реестру. Ничего не устанавливает.
 */
class MirrorSync
{
    /** @var Workspace */
    private $ws;

    public function __construct(Workspace $ws)
    {
        $this->ws = $ws;
    }

    /**
     * Дослать в зеркало то, чего там не хватает по реестру (`publish`).
     *
     * Штатно зеркало пополняет `add`/`update`, и расхождения не бывает. Но если
     * пакет вводили там, где записи в зеркало нет, архив остаётся только в
     * `core/packages/` — команда находит его по сумме и заливает. Идемпотентна.
     *
     * @return array<int, array{package: string, archive: string, action: string, message: string}>
     */
    public function publish(bool $dryRun = false): array
    {
        $rows = [];
        foreach ($this->ws->lock()->read() as $name => $entry) {
            $row = ['package' => (string) $name, 'archive' => (string) $entry['archive']];
            try {
                $rows[] = $row + $this->publishOne((string) $entry['archive'], (string) ($entry['sha256'] ?? ''), $dryRun);
            } catch (\RuntimeException $e) {
                $rows[] = $row + ['action' => 'error', 'message' => $e->getMessage()];
            }
        }

        return $rows;
    }

    /**
     * @return array{action: string, message: string}
     */
    private function publishOne(string $archive, string $sha256, bool $dryRun): array
    {
        if ($sha256 === '') {
            return ['action' => 'error', 'message' => 'в реестре нет sha256 архива'];
        }

        $mirror = $this->ws->mirror();
        $source = $this->localSource($archive, $sha256);
        if ($source === null && !$dryRun) {
            // Локально архива нет: если он всё же есть в зеркале, fetch отдаст
            // файл, и дальше publish решит, чего объекту не хватает.
            $fetched = $mirror->fetch($archive, $sha256);
            if ($fetched !== null && Workspace::verifyChecksum($fetched, $sha256) === null) {
                $source = $fetched;
            }
        }
        if ($source === null && !$mirror->has($archive)) {
            return ['action' => 'error', 'message' => 'архива нет ни локально, ни в зеркале: возьмите его у того, кто вводил'
                . ' пакет, и повторите через update --source=file --file=<путь>'];
        }
        if ($source === null && !$dryRun) {
            return ['action' => 'error', 'message' => 'архив в зеркале есть, но получить его с суммой из реестра не удалось — разбирайтесь руками'];
        }

        $result = $mirror->publish((string) $source, $archive, $sha256, $dryRun);
        $done = $result['changed'] ? ($dryRun ? 'план' : 'залит') : 'ok';

        return ['action' => $result['success'] ? $done : 'error', 'message' => $result['message']];
    }

    /**
     * Скачать в локальный кэш всё, чего в нём нет по реестру (`warm`): копия
     * сайта для разработчика должна уехать со всеми архивами, если доступа к
     * удалённому зеркалу у получателя не будет. При локальном зеркале — пусто.
     *
     * @return array<int, array{package: string, archive: string, action: string, message: string}>
     */
    public function warm(): array
    {
        $mirror = $this->ws->mirror();
        $rows = [];

        foreach ($this->ws->lock()->read() as $name => $entry) {
            $archive = (string) ($entry['archive'] ?? '');
            $sha256 = (string) ($entry['sha256'] ?? '');
            $row = ['package' => (string) $name, 'archive' => $archive, 'action' => 'ok', 'message' => 'архив на месте'];

            if ($sha256 === '') {
                $rows[] = ['action' => 'error', 'message' => 'в реестре нет sha256 архива'] + $row;
                continue;
            }

            $local = $mirror->localPath($archive);
            if ($local !== null && hash_file('sha256', $local) === $sha256) {
                $rows[] = $row;
                continue;
            }

            $fetched = $this->ws->fetchVerified($entry);
            $row['action'] = $fetched['path'] === null ? 'error' : 'fetch';
            $row['message'] = $fetched['path'] === null ? $fetched['error'] : 'архив скачан в кэш';
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Локальный файл архива с нужной суммой: кэш зеркала либо `core/packages/`.
     */
    private function localSource(string $archive, string $sha256): ?string
    {
        $candidates = [
            $this->ws->mirror()->localPath($archive),
            $this->ws->installer()->packagesPath() . $archive,
        ];

        foreach ($candidates as $path) {
            if ($path !== null && is_readable($path) && hash_file('sha256', $path) === $sha256) {
                return $path;
            }
        }

        return null;
    }
}
