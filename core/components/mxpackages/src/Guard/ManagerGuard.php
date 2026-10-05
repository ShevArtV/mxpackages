<?php

declare(strict_types=1);

namespace MxPackages\Guard;

use MxPackages\Log\Logger;

/**
 * Запрет установки пакетов из админки.
 *
 * Пакет, поставленный кликом в «Установщике», не попадает в реестр — и сайт с
 * ним больше не собрать заново. Права здесь не помогают: процессор проверяет
 * `packages`, а пользователь с `sudo` проходит любую проверку. Поэтому запрос к
 * процессору отбивается до его запуска, на `OnMODXInit`.
 *
 * Включается настройкой `mxpackages.block_manager_install`. CLI не трогается
 * никогда: `mxpackages` ходит теми же процессорами.
 */
final class ManagerGuard
{
    public const SETTING = 'mxpackages.block_manager_install';

    /** Процессоры ядра, которые ставят, снимают или скачивают пакеты и меняют провайдеров. */
    public const DENY = [
        'workspace/packages/install',
        'workspace/packages/uninstall',
        'workspace/packages/remove',
        'workspace/packages/update',
        'workspace/packages/update-remote',
        'workspace/packages/updatefromgrid',
        'workspace/packages/upload',
        'workspace/packages/scanlocal',
        'workspace/packages/purge',
        'workspace/packages/version/remove',
        // Скачивание с провайдера кладёт архив в core/packages мимо зеркала —
        // дальше один клик до установки.
        'workspace/packages/rest/download',
        'workspace/packages/dependency/download',
        'workspace/providers/create',
        'workspace/providers/update',
        'workspace/providers/remove',
        'workspace/providers/updatefromgrid',
    ];

    /** @var \modX */
    private $modx;

    public function __construct(\modX $modx)
    {
        $this->modx = $modx;
    }

    public function guard(?string $contextKey): void
    {
        if (PHP_SAPI === 'cli' || $contextKey !== 'mgr' || !$this->modx->getOption(self::SETTING, null, false)) {
            return;
        }

        $action = isset($_REQUEST['action']) && is_string($_REQUEST['action']) ? $_REQUEST['action'] : '';
        $denied = self::denied((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''), $action);
        if ($denied === null) {
            return;
        }

        $message = 'Пакеты на этом сайте ставятся только через реестр mxPackages (CLI), не из админки.'
            . " ({$denied})";
        $user = isset($this->modx->user) && is_object($this->modx->user) ? (string) $this->modx->user->get('username') : '';
        (new Logger($this->modx))->error('Отбито: ' . $message, ['user' => $user, 'uri' => $_SERVER['REQUEST_URI'] ?? '']);

        if (!headers_sent()) {
            header('Content-Type: application/json; charset=UTF-8');
        }
        echo json_encode(['success' => false, 'message' => $message, 'total' => 0, 'data' => [], 'object' => []], JSON_UNESCAPED_UNICODE);
        exit;
    }

    /**
     * Чистое решение по скрипту и action: запрещённый процессор либо null.
     */
    public static function denied(string $script, string $action): ?string
    {
        if (!preg_match('#/connectors/index\.php$#i', str_replace('\\', '/', $script))) {
            return null;
        }
        // Ядро приводит action к нижнему регистру и режет крайние слэши — так же и здесь.
        $action = strtolower(trim(trim($action), '/'));

        return in_array($action, self::DENY, true) ? $action : null;
    }
}
