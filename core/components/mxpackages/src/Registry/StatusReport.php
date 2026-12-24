<?php

declare(strict_types=1);

namespace MxPackages\Registry;

/**
 * Чем сайт и зеркало расходятся с реестром. Ничего не меняет.
 */
class StatusReport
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
     * Вердикты: ok, missing (не стоит), outdated (стоит ниже), ahead (стоит новее),
     * content (версия та же, архив другой), no_archive (архива нет в зеркале),
     * checksum (архив не сошёлся по sha256), unlocked (стоит, но в реестре нет).
     *
     * @return array<int, array{package: string, wanted: string, installed: string, verdict: string, note: string}>
     */
    public function status(): array
    {
        $state = $this->state->packages();
        $rows = [];

        foreach ($this->ws->lock()->read() as $name => $entry) {
            $key = strtolower((string) $name);
            [$verdict, $note] = $this->compareSite($entry, $state[$key] ?? null);
            if ($verdict !== 'ok') {
                [$verdict, $note] = $this->checkArchive($entry) ?? [$verdict, $note];
            }

            $rows[] = [
                'package' => (string) $name,
                'wanted' => (string) $entry['version'],
                'installed' => $state[$key]['version'] ?? '—',
                'verdict' => $verdict,
                'note' => $note,
            ];
            unset($state[$key]);
        }

        foreach ($state as $item) {
            $rows[] = [
                'package' => $item['name'],
                'wanted' => '—',
                'installed' => $item['version'],
                'verdict' => 'unlocked',
                'note' => 'поставлен мимо реестра — зафиксируй командой lock --apply',
            ];
        }

        return $rows;
    }

    /**
     * Архивы зеркала, на которые не ссылается ни одна запись реестра: они не
     * встанут никогда. Зеркало, которое перечислить нельзя (HTTP), сирот не даёт.
     *
     * @return array<int, array{archive: string, size: int}>
     * @throws \RuntimeException Зеркало не ответило.
     */
    public function orphans(): array
    {
        $wanted = array_flip(array_column($this->ws->lock()->read(), 'archive'));

        $orphans = [];
        foreach ($this->ws->mirror()->listArchives() as $name => $size) {
            if (!isset($wanted[$name])) {
                $orphans[] = ['archive' => (string) $name, 'size' => (int) $size];
            }
        }

        return $orphans;
    }

    /**
     * @param array<string, mixed>      $entry
     * @param array<string, mixed>|null $item  Строка InstalledState.
     * @return array{0: string, 1: string} вердикт и примечание
     */
    private function compareSite(array $entry, ?array $item): array
    {
        if ($item === null) {
            return ['missing', ''];
        }
        $order = version_compare($item['version'], (string) $entry['version']);
        if ($order < 0) {
            return ['outdated', ''];
        }
        if ($order > 0) {
            return ['ahead', 'реестр отстал — зафиксируй командой lock --apply или откати: install --downgrade --apply'];
        }

        $expected = (string) ($entry['sha256'] ?? '');
        if ($item['sha256'] !== null) {
            return $item['sha256'] === $expected
                ? ['ok', '']
                : ['content', 'та же версия из другого архива — install --apply поставит архив реестра'];
        }

        // Ставили не этой версией mxPackages: судим по архиву, оставшемуся на сайте.
        $archive = $this->ws->installer()->packagesPath() . $entry['archive'];
        if (!is_readable($archive)) {
            return ['ok', 'из какого архива поставлен — неизвестно, сверить можно только переустановкой'];
        }

        return hash_file('sha256', $archive) === $expected
            ? ['ok', '']
            : ['content', 'архив на сайте не тот, что в реестре — поставь заново: reinstall --apply'];
    }

    /**
     * Можно ли поставить пакет из зеркала; null — архив на месте.
     *
     * @param array<string, mixed> $entry
     * @return array{0: string, 1: string}|null
     */
    private function checkArchive(array $entry): ?array
    {
        $mirror = $this->ws->mirror();
        $archive = (string) $entry['archive'];
        try {
            if (!$mirror->has($archive)) {
                return ['no_archive', 'архива нет в зеркале ' . $mirror->describe()];
            }
        } catch (\RuntimeException $e) {
            return ['no_archive', $e->getMessage()];
        }

        // Сумму сверяем, только когда архив уже на диске: выкачивать зеркало ради
        // отчёта нельзя. Расхождение поймает установка.
        $local = $mirror->localPath($archive);

        return $local !== null && hash_file('sha256', $local) !== ($entry['sha256'] ?? '')
            ? ['checksum', 'sha256 архива не совпал с реестром']
            : null;
    }
}
