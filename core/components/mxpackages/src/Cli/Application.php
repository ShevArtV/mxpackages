<?php

declare(strict_types=1);

namespace MxPackages\Cli;

use MxPackages\Config\ProjectConfig;
use MxPackages\Registry\WorkspaceFactory;
use MxPackages\Support\Owner;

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
        if (array_intersect($argv, ['--help', '-h'])) {
            $argv = ['help'];
        }
        try {
            $args = new Arguments($argv);
        } catch (\InvalidArgumentException $e) {
            $this->out->line('✗ ' . $e->getMessage());
            $this->out->line('Справка: mxpackages help');

            return 1;
        }
        if ($args->command() === 'help') {
            $this->out->line(Help::TEXT);

            return 0;
        }

        $file = $args->value('config') ?? (string) getenv(self::ENV_CONFIG);
        if ($file === '') {
            $this->out->line('Не задан конфиг: --config=<путь> или переменная ' . self::ENV_CONFIG);

            return 1;
        }

        try {
            $config = ProjectConfig::fromFile($file);
            $modx = $this->bootModx($config, $args->flag('allow-root'));
            $workspace = WorkspaceFactory::create($modx, $config);

            return (new Commands($workspace, $config, $args, $this->out))->run($args->command());
        } catch (\Throwable $e) {
            $this->out->line('✗ ' . $e->getMessage());

            return 1;
        }
    }

    /**
     * MODX в контексте mgr от пользователя из конфига: процессорам
     * `workspace/packages/*` нужны и контекст, и право `packages`.
     */
    private function bootModx(ProjectConfig $config, bool $allowRoot): \modX
    {
        $coreConfig = $config->modxRoot() . 'config.core.php';
        if (!is_readable($coreConfig)) {
            throw new \RuntimeException("Не найден {$coreConfig}: проверьте modx_root в конфиге");
        }

        if (!defined('MODX_API_MODE')) {
            define('MODX_API_MODE', true);
        }
        require_once $coreConfig;
        $this->checkOwner(MODX_CORE_PATH, $allowRoot);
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

    /**
     * До подъёма MODX: он сам пишет в core/cache от текущего пользователя.
     */
    private function checkOwner(string $corePath, bool $allowRoot): void
    {
        $owner = Owner::ofSite($corePath);
        if ($owner === null || !function_exists('posix_geteuid')) {
            return;
        }
        $refusal = Owner::refusal(posix_geteuid(), $owner, $allowRoot);
        if ($refusal !== null) {
            throw new \RuntimeException($refusal);
        }
        $warning = Owner::warning(posix_geteuid(), $owner);
        if ($warning !== null) {
            $this->out->line('⚠ ' . $warning);
        }
    }
}
