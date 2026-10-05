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
     * no_archive (архива нет в зеркале), checksum (архив не сошёлся по sha256),
     * unlocked (стоит, но в реестре нет).
     *
     * @return array<int, array{package: string, wanted: string, installed: string, verdict: string, note: string}>
     */
    public function status(): array
    {
        $mirror = $this->ws->mirror();
        $state = $this->state->packages();
        $rows = [];

        foreach ($this->ws->lock()->read() as $name => $entry) {
            $key = strtolower((string) $name);
            $installed = $state[$key]['version'] ?? null;
            $note = '';

            if ($installed === null) {
                $verdict = 'missing';
            } elseif (version_compare($installed, $entry['version'], '<')) {
                $verdict = 'outdated';
            } elseif (version_compare($installed, $entry['version'], '>')) {
                $verdict = 'ahead';
                $note = 'реестр отстал — зафиксируй командой lock или откати установку';
            } else {
                $verdict = 'ok';
            }

            if ($verdict !== 'ok') {
                if (!$mirror->has((string) $entry['archive'])) {
                    $verdict = 'no_archive';
                    $note = 'архива нет в зеркале ' . $mirror->describe();
                } else {
                    // Сумму сверяем, только когда архив уже на диске: выкачивать
                    // зеркало ради отчёта нельзя. Расхождение поймает установка.
                    $local = $mirror->localPath((string) $entry['archive']);
                    if ($local !== null && hash_file('sha256', $local) !== $entry['sha256']) {
                        $verdict = 'checksum';
                        $note = 'sha256 архива не совпал с реестром';
                    }
                }
            }

            $rows[] = [
                'package' => (string) $name,
                'wanted' => (string) $entry['version'],
                'installed' => $installed ?? '—',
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
                'note' => 'поставлен мимо реестра — зафиксируй командой lock',
            ];
        }

        return $rows;
    }

    /**
     * Архивы зеркала, на которые не ссылается ни одна запись реестра: они не
     * встанут никогда. Зеркало, которое перечислить нельзя (HTTP), сирот не даёт.
     *
     * @return array<int, array{archive: string, size: int}>
     */
    public function orphans(): array
    {
        $wanted = [];
        foreach ($this->ws->lock()->read() as $entry) {
            if (!empty($entry['archive'])) {
                $wanted[(string) $entry['archive']] = true;
            }
        }

        $orphans = [];
        foreach ($this->ws->mirror()->listArchives() as $name => $size) {
            if (!isset($wanted[$name])) {
                $orphans[] = ['archive' => (string) $name, 'size' => (int) $size];
            }
        }

        return $orphans;
    }
}
