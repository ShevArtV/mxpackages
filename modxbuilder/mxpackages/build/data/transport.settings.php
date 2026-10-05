<?php
/**
 * Системные настройки mxPackages.
 *
 * @var modxBuilder $this
 * @var string $namespace
 */

/** @var modSystemSetting $setting */
$setting = $this->modx->newObject('modSystemSetting');
$setting->fromArray([
    'key' => 'mxpackages.block_manager_install',
    'value' => '0',
    'xtype' => 'combo-boolean',
    'namespace' => $namespace,
    'area' => 'mxpackages',
    'editedon' => null,
], '', true, true);

return [$setting];
