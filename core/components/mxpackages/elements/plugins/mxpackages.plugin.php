<?php

/**
 * mxPackages: запрет установки пакетов из админки (событие OnMODXInit).
 *
 * @var modX  $modx
 * @var array $scriptProperties
 */

if ($modx->event->name !== 'OnMODXInit') {
    return;
}

$corePath = $modx->getOption('mxpackages.core_path', null, MODX_CORE_PATH . 'components/mxpackages/');
require_once $corePath . 'autoload.php';

(new \MxPackages\Guard\ManagerGuard($modx))->guard(isset($scriptProperties['contextKey']) ? (string) $scriptProperties['contextKey'] : null);
