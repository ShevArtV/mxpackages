<?php

/**
 * Плагин mxPackages: создать, обновить код, привязать к OnMODXInit.
 *
 * Приоритет события и выключенность существующего плагина — настройки сайта, их не меняем.
 * Код кладётся в базу, а не статичным файлом: плагину не нужен медиаисточник.
 *
 * @var xPDOTransport $transport
 * @var array $options
 */

if ($options[xPDOTransport::PACKAGE_ACTION] === xPDOTransport::ACTION_UNINSTALL) {
    return true;
}

$modx = $transport->xpdo;
$file = $modx->getOption('core_path') . 'components/mxpackages/elements/plugins/mxpackages.plugin.php';
$code = is_file($file) ? trim((string) preg_replace('#^<\?php#', '', (string) file_get_contents($file))) : '';
if ($code === '') {
    $modx->log(xPDO::LOG_LEVEL_ERROR, '[mxpackages] плагин не обновлён: не прочитан ' . $file);

    return false;
}

$plugin = $modx->getObject('modPlugin', ['name' => 'mxPackages']);
if ($plugin === null) {
    $category = $modx->getObject('modCategory', ['category' => 'mxPackages']);
    $plugin = $modx->newObject('modPlugin');
    $plugin->fromArray([
        'name' => 'mxPackages',
        'description' => 'Запрет установки пакетов из админки: пакеты ставятся командой mxpackages по реестру.',
        'category' => $category === null ? 0 : (int) $category->get('id'),
        'disabled' => 0,
    ]);
}
if (!$plugin->get('static')) {
    $plugin->set('plugincode', $code);
}
// Код прежний — не сохраняем: OnPluginSave зря запустил бы чужие плагины.
if ($plugin->isDirty('plugincode') && !$plugin->save()) {
    $modx->log(xPDO::LOG_LEVEL_ERROR, '[mxpackages] плагин не обновлён: база не приняла запись');

    return false;
}

$key = ['pluginid' => (int) $plugin->get('id'), 'event' => 'OnMODXInit'];
if ($modx->getObject('modPluginEvent', $key) === null) {
    $event = $modx->newObject('modPluginEvent');
    $event->fromArray($key + ['priority' => 0, 'propertyset' => 0], '', true, true);
    if (!$event->save()) {
        $modx->log(xPDO::LOG_LEVEL_ERROR, '[mxpackages] плагин не привязан к OnMODXInit: база не приняла запись');

        return false;
    }
}

return true;
