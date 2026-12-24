<?php

/**
 * mxPackages: защита от установки пакетов из админки (событие OnMODXInit).
 *
 * @var modX $modx
 */

if (!isset($modx) || PHP_SAPI === 'cli' || $modx->event->name !== 'OnMODXInit'
    || !$modx->getOption('mxpackages.block_manager_install', null, false)
) {
    return;
}

$autoload = $modx->getOption('mxpackages.core_path', null, MODX_CORE_PATH . 'components/mxpackages/') . 'autoload.php';
if (!is_file($autoload)) {
    $modx->log(modX::LOG_LEVEL_ERROR, '[mxpackages] нет файлов пакета: ' . $autoload . ' — установка из админки не ограничена');

    return;
}

try {
    require_once $autoload;
    (new \MxPackages\Guard\ManagerGuard($modx))->guard();
} catch (\Throwable $e) {
    $modx->log(modX::LOG_LEVEL_ERROR, '[mxpackages] защита от установки из админки не сработала: ' . $e->getMessage());
}
