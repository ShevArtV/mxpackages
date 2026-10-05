<?php
/**
 * Плагин mxPackages: на OnMODXInit отбивает установку пакетов из админки,
 * когда включена настройка mxpackages.block_manager_install.
 *
 * Код кладётся в базу, а не статичным файлом: плагину не нужен медиаисточник.
 *
 * @var modxBuilder $this
 */

$file = $this->config['source_core'] . 'elements/plugins/mxpackages.plugin.php';
$code = is_readable($file) ? (string) file_get_contents($file) : '';
if ($code === '') {
    $this->modx->log(modX::LOG_LEVEL_ERROR, '[mxpackages] Не найден файл плагина: ' . $file);

    return null;
}

/** @var modPlugin $plugin */
$plugin = $this->modx->newObject('modPlugin');
$plugin->fromArray([
    'name' => 'mxPackages',
    'description' => 'Запрет установки пакетов из админки: пакеты ставятся командой mxpackages по реестру.',
    'plugincode' => trim((string) preg_replace('#^<\?php#', '', $code)),
    'static' => 0,
    'disabled' => 0,
], '', true, true);

/** @var modPluginEvent $event */
$event = $this->modx->newObject('modPluginEvent');
$event->fromArray(['event' => 'OnMODXInit', 'priority' => 0, 'propertyset' => 0], '', true, true);
$events = [$event];
$plugin->addMany($events, 'PluginEvents');

return [$plugin];
