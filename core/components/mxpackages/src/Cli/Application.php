<?php

declare(strict_types=1);

namespace MxPackages\Cli;

use MxPackages\Config\ProjectConfig;
use MxPackages\Registry\WorkspaceFactory;

/**
 * Точка входа CLI: конфиг → MODX в контексте mgr → подкоманда.
 */
final class Application
{
    public const ENV_CONFIG = 'MXPACKAGES_CONFIG';

    /** @var Output */
    private $out;

    public function __construct(?Output $out = null)
    {
        $this->out = $out ?: new Output();
    }

    /**
     * @param array<int, string> $argv без имени скрипта
     */
    public function run(array $argv): int
    {
        $args = new Arguments($argv);
        $command = $args->positional(0) ?? 'help';

        if (!in_array($command, Commands::LIST, true)) {
            $this->help($command === 'help' ? null : $command);

            return $command === 'help' ? 0 : 1;
        }

        $file = $args->value('config') ?? (string) getenv(self::ENV_CONFIG);
        if ($file === '') {
            $this->out->line('Не задан конфиг: --config=<путь> или переменная ' . self::ENV_CONFIG);

            return 1;
        }

        try {
            $config = ProjectConfig::fromFile($file);
            $modx = $this->bootModx($config);
            $workspace = WorkspaceFactory::create($modx, $config);

            return (new Commands($workspace, $config, $args, $this->out))->run($command);
        } catch (\Throwable $e) {
            $this->out->line('✗ ' . $e->getMessage());

            return 1;
        }
    }

    /**
     * MODX в контексте mgr от пользователя из конфига: процессорам
     * `workspace/packages/*` нужны и контекст, и право `packages`.
     */
    private function bootModx(ProjectConfig $config): \modX
    {
        $coreConfig = $config->modxRoot() . 'config.core.php';
        if (!is_readable($coreConfig)) {
            throw new \RuntimeException("Не найден {$coreConfig}: проверьте modx_root в конфиге");
        }

        if (!defined('MODX_API_MODE')) {
            define('MODX_API_MODE', true);
        }
        require_once $coreConfig;
        require_once MODX_CORE_PATH . 'model/modx/modx.class.php';

        $modx = new \modX();
        $modx->initialize('mgr');
        $modx->getService('error', 'error.modError');
        $modx->setLogLevel(\modX::LOG_LEVEL_ERROR);
        $modx->setLogTarget('ECHO');

        $user = $modx->getObject('modUser', $config->userId());
        if (!$user) {
            throw new \RuntimeException('Пользователь id=' . $config->userId() . ' не найден: задайте user в конфиге');
        }
        $modx->user = $user;

        return $modx;
    }

    private function help(?string $unknown): void
    {
        if ($unknown !== null) {
            $this->out->line("Неизвестная команда: {$unknown}");
            $this->out->line();
        }
        $this->out->line('mxpackages <команда> [имя] --config=<путь> [--apply]');
        $this->out->line();
        $this->out->line('  status                   расхождения сайта и зеркала с реестром');
        $this->out->line('  install [--downgrade]    привести сайт к реестру');
        $this->out->line('  reinstall <имя>          поставить пакет заново той же версией');
        $this->out->line('  add <имя> --source=<провайдер>|file [--file=<zip>] [--version=<v>]');
        $this->out->line('  update <имя> | --check   поднять версию / что новее у провайдера');
        $this->out->line('  remove <имя>             миграция удаления + запись из реестра');
        $this->out->line('  lock [--force]           пересобрать реестр по сайту');
        $this->out->line('  publish                  дослать в зеркало недостающие архивы');
        $this->out->line('  warm                     скачать архивы реестра в локальный кэш');
        $this->out->line('  prune [--keep=2]         убрать старые версии из core/packages/');
        $this->out->line('  providers                привести провайдеров к providers.php');
        $this->out->line();
        $this->out->line('Без --apply команды, меняющие сайт, только показывают план.');
    }
}
