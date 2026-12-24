<?php

declare(strict_types=1);

namespace MxPackages\Cli;

use MxPackages\Config\ProjectConfig;
use MxPackages\Http\Downloader;
use MxPackages\Mirror\LocalPackageMirror;
use MxPackages\Modx\ProviderClient;
use MxPackages\Registry\InstalledState;
use MxPackages\Registry\LockBuilder;
use MxPackages\Registry\LockInstaller;
use MxPackages\Registry\MirrorPruner;
use MxPackages\Registry\MirrorSync;
use MxPackages\Registry\PackageAdder;
use MxPackages\Registry\PackageRemover;
use MxPackages\Registry\Pruner;
use MxPackages\Registry\ProviderSync;
use MxPackages\Registry\StatusReport;
use MxPackages\Registry\Workspace;
use MxPackages\Registry\WorkspaceFactory;
use MxPackages\Support\ProcessLock;

/**
 * Обработчики подкоманд. Каждый возвращает код выхода.
 *
 * По умолчанию команда, меняющая сайт, только показывает план; выполняет — `--apply`.
 */
final class Commands
{
    private const LOCK_WAIT = 30;

    /** @var Workspace */
    private $ws;

    /** @var ProjectConfig */
    private $config;

    /** @var Arguments */
    private $args;

    /** @var Output */
    private $out;

    public function __construct(Workspace $ws, ProjectConfig $config, Arguments $args, Output $out)
    {
        $this->ws = $ws;
        $this->config = $config;
        $this->args = $args;
        $this->out = $out;
    }

    public function run(string $command): int
    {
        $this->out->line('Зеркало: ' . $this->ws->mirror()->describe());
        $this->out->line('Реестр:  ' . $this->ws->lock()->path());
        $this->out->line();

        if (!$this->apply() && $command !== 'warm') {
            return $this->dispatch($command);
        }
        $lock = ProcessLock::acquire($this->ws->installer()->packagesPath() . '.mxpackages.lock', self::LOCK_WAIT);
        try {
            return $this->dispatch($command);
        } finally {
            $lock->release();
        }
    }

    private function dispatch(string $command): int
    {
        switch ($command) {
            case 'status':
                return $this->status();
            case 'publish':
            case 'warm':
                return $this->mirrorSync($command);
            case 'install':
                return $this->rows(
                    (new LockInstaller($this->ws))->install(!$this->apply(), $this->args->flag('downgrade')),
                    ['package' => 'пакет', 'action' => 'действие', 'message' => 'результат'],
                    'привести сайт к реестру'
                );
            case 'reinstall':
                return $this->single((new LockInstaller($this->ws))->reinstall($this->target(), !$this->apply()), 'поставить заново');
            case 'add':
            case 'update':
                return $this->add($command);
            case 'remove':
                return $this->remove();
            case 'lock':
                return $this->lock();
            case 'prune':
                return $this->prune();
            case 'mirror-prune':
                return $this->mirrorPrune();
            case 'providers':
                $http = new Downloader(180, $this->config->allowHttp(), $this->config->maxDownloadBytes());

                return $this->rows(
                    (new ProviderSync($this->ws->modx(), $this->config->providersPath(), $http))->sync($this->apply()),
                    ['provider' => 'провайдер', 'action' => 'действие', 'note' => 'примечание'],
                    'применить'
                );
        }

        return 1;
    }

    private function status(): int
    {
        $report = new StatusReport($this->ws, new InstalledState($this->ws->modx()));
        $rows = $report->status();
        $this->out->table($rows, ['package' => 'пакет', 'wanted' => 'нужно', 'installed' => 'стоит', 'verdict' => 'вердикт', 'note' => 'примечание']);
        $problems = array_filter($rows, static function (array $row): bool {
            return $row['verdict'] !== 'ok';
        });
        $this->out->line();
        $this->out->line('Всего: ' . count($rows) . ', расхождений: ' . count($problems));

        try {
            $orphans = $report->orphans();
        } catch (\RuntimeException $e) {
            $orphans = [];
            $this->out->line('⚠ состав зеркала не получен: ' . $e->getMessage());
        }
        if ($orphans) {
            $this->out->line();
            $this->out->line('В зеркале лишнее (нет в реестре): ' . count($orphans) . ', '
                . Output::megabytes((int) array_sum(array_column($orphans, 'size'))));
            foreach ($orphans as $orphan) {
                $this->out->line('  ' . $orphan['archive']);
            }
        }

        return $problems ? 1 : 0;
    }

    private function mirrorSync(string $command): int
    {
        $sync = new MirrorSync($this->ws);
        $rows = $command === 'publish' ? $sync->publish(!$this->apply()) : $sync->warm();

        return $this->rows(
            $rows,
            ['package' => 'пакет', 'archive' => 'архив', 'action' => 'действие', 'message' => 'результат'],
            $command === 'publish' ? 'привести зеркало к реестру' : null
        );
    }

    private function add(string $command): int
    {
        $adder = new PackageAdder($this->ws, $this->config->confirmSha256());
        if ($command === 'update' && $this->args->flag('check')) {
            $this->out->table($adder->checkUpdates(), ['package' => 'пакет', 'current' => 'в реестре', 'available' => 'у провайдера']);

            return 0;
        }

        $file = $this->args->value('file');
        $source = $this->args->value('source') ?? ($file !== null ? ProviderClient::ORIGIN_FILE : null);
        $result = $adder->add(
            $this->target(),
            $source,
            $this->args->value('version'),
            $file,
            $this->apply(),
            $this->args->flag('force'),
            $this->args->value('sha256'),
            $this->args->value('id')
        );
        if ($result['success'] && $this->apply()) {
            $this->out->line('Не забудь закоммитить реестр.');
        }

        return $this->single($result, 'установить');
    }

    private function remove(): int
    {
        $remover = new PackageRemover(
            $this->ws,
            WorkspaceFactory::migrationsDir($this->config, (string) $this->ws->modx()->getOption('core_path')),
            $this->config->modxRoot(),
            $this->config->userId()
        );
        $result = $remover->remove($this->target(), $this->apply());
        $this->out->line(($result['success'] ? '✓ ' : '✗ ') . $result['message']);
        if ($result['migration']) {
            $this->out->line('  миграция: ' . $result['migration']);
        }

        return $result['success'] ? 0 : 1;
    }

    private function lock(): int
    {
        $result = (new LockBuilder($this->ws, new InstalledState($this->ws->modx())))
            ->rebuild($this->apply(), $this->args->flag('force'));

        $rows = [];
        foreach ($result['entries'] as $name => $entry) {
            $rows[] = ['package' => (string) $name, 'version' => (string) $entry['version'], 'origin' => (string) ($entry['origin'] ?? '')];
        }
        $this->out->table($rows, ['package' => 'пакет', 'version' => 'версия', 'origin' => 'источник']);
        $this->out->line();
        foreach ($result['warnings'] as $warning) {
            $this->out->line('  ⚠ ' . $warning);
        }
        foreach ($result['blocked'] as $blocked) {
            $this->out->line('  ⚠ ' . $blocked);
        }
        if ($result['missing']) {
            $this->out->line('  ⚠ в реестре есть, на сайте нет — из реестра уйдут: ' . implode(', ', $result['missing']));
        }

        if ($result['written']) {
            $this->out->line('✓ Реестр пересобран: ' . count($result['entries']) . ' пакетов.');

            return $result['warnings'] ? 1 : 0;
        }
        if ($this->apply()) {
            $this->out->line('✗ Реестр не перезаписан: сначала выполни install --apply. Если перемены намеренные, повтори с --force.');

            return 1;
        }
        $this->out->line('Это план. Повтори с --apply, чтобы записать реестр.');

        return 0;
    }

    private function prune(): int
    {
        $keep = $this->args->number('keep', 2);
        $result = (new Pruner($this->ws, new InstalledState($this->ws->modx())))->prune($keep, $this->apply());
        $rows = array_map(static function (array $row): array {
            return ['signature' => $row['signature'], 'action' => $row['action'], 'size' => Output::megabytes($row['size'])];
        }, $result);
        $this->out->table($rows, ['signature' => 'signature', 'action' => 'действие', 'size' => 'объём']);
        $this->out->line();
        $this->out->line('Оставляем актуальную версию плюс ' . $keep . ' предыдущих.');
        $this->out->line(($this->apply() ? 'Освобождено: ' : 'Освободится: ')
            . Output::megabytes((int) array_sum(array_column($result, 'size'))) . ' в ' . count($result) . ' версиях.');
        if (!$this->apply() && $result) {
            $this->out->line('Это план. Повтори с --apply, чтобы удалить.');
        }

        return 0;
    }

    private function mirrorPrune(): int
    {
        $mirror = $this->ws->mirror();
        if (!$mirror instanceof LocalPackageMirror) {
            throw new \RuntimeException('mirror-prune чистит только зеркало-каталог: запустите команду на сервере, где оно лежит');
        }
        $also = array_values(array_filter(array_map('trim', explode(',', (string) $this->args->value('also')))));
        $keep = $this->args->number('keep', 2);
        $result = (new MirrorPruner($mirror, $this->ws->lock()))->prune($keep, $also, $this->apply());
        if (!$also) {
            $this->out->line('⚠ учтён только свой реестр: если зеркалом пользуются другие сайты, перечислите их реестры в --also');
        }
        $this->out->line("Архивы из реестров остаются, из прочих — по {$keep} новейших на пакет.");
        $this->out->line('Объём: ' . Output::megabytes((int) array_sum(array_column($result, 'size'))));

        return $this->rows($result, ['archive' => 'архив', 'action' => 'действие'], 'удалить');
    }

    /**
     * Табличный результат: код 1, если есть строка с action=error.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, string>            $headers
     */
    private function rows(array $rows, array $headers, ?string $planHint): int
    {
        $this->out->table($rows, $headers);
        $errors = array_filter($rows, static function (array $row): bool {
            return ($row['action'] ?? '') === 'error';
        });
        $this->out->line();
        $this->out->line('Строк: ' . count($rows) . ', ошибок: ' . count($errors));
        if ($planHint !== null && !$this->apply()) {
            $this->out->line("Это план. Повтори с --apply, чтобы {$planHint}.");
        }

        return $errors ? 1 : 0;
    }

    /**
     * @param array{success: bool, message: string} $result
     */
    private function single(array $result, string $planHint): int
    {
        $this->out->line(($result['success'] ? '✓ ' : '✗ ') . $result['message']);
        if (!$this->apply()) {
            $this->out->line();
            $this->out->line("Это план. Повтори с --apply, чтобы {$planHint}.");
        }

        return $result['success'] ? 0 : 1;
    }

    private function target(): string
    {
        return (string) $this->args->positional(1);
    }

    private function apply(): bool
    {
        return $this->args->flag('apply');
    }
}
