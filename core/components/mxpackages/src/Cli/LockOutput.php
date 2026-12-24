<?php

declare(strict_types=1);

namespace MxPackages\Cli;

/** Итог команды `lock` для человека и код завершения. */
final class LockOutput
{
    /** @var Output */
    private $out;

    public function __construct(Output $out)
    {
        $this->out = $out;
    }

    /**
     * @param array<string, mixed> $result Результат LockBuilder::rebuild().
     */
    public function show(array $result, bool $apply): int
    {
        $rows = [];
        foreach ($result['entries'] as $name => $entry) {
            $rows[] = ['package' => (string) $name, 'version' => (string) $entry['version'], 'origin' => (string) ($entry['origin'] ?? '')];
        }
        $this->out->table($rows, ['package' => 'пакет', 'version' => 'версия', 'origin' => 'источник']);
        $this->out->line();
        foreach (array_merge($result['notices'], $result['warnings'], $result['blocked']) as $line) {
            $this->out->line('  ⚠ ' . $line);
        }
        foreach ($result['refused'] as $refused) {
            $this->out->line('  ✗ ' . $refused);
        }
        if ($result['missing']) {
            $this->out->line('  ⚠ в реестре есть, на сайте нет — из реестра уйдут: ' . implode(', ', $result['missing']));
        }
        $refusals = count($result['refused']);

        if ($result['written']) {
            $this->out->line($refusals
                ? "⚠ Реестр записан не полностью: отказов {$refusals}, эти пакеты остались как были."
                : '✓ Реестр пересобран: ' . count($result['entries']) . ' пакетов.');

            return $refusals || $result['warnings'] ? 1 : 0;
        }
        if ($apply) {
            $this->out->line($result['missing'] || $result['blocked']
                ? '✗ Реестр не перезаписан: сначала выполни install --apply. Если перемены намеренные, повтори с --force.'
                : '✗ Реестр не перезаписан: ни один пакет зафиксировать не удалось, причины выше.');

            return 1;
        }
        $this->out->line('Это план. Повтори с --apply, чтобы записать реестр.');

        return $refusals ? 1 : 0;
    }
}
