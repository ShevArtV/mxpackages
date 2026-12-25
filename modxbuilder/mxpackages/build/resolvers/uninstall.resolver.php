<?php

/**
 * Удаление пакета: убрать свой плагин, настройку и категорию.
 *
 * После обновления MODX считает их существовавшими до пакета и при удалении
 * оставляет, а файлов, на которые ссылается плагин, уже нет.
 *
 * @var xPDOTransport $transport
 * @var array $options
 */

if ($options[xPDOTransport::PACKAGE_ACTION] !== xPDOTransport::ACTION_UNINSTALL) {
    return true;
}

$own = [
    'modPlugin' => ['name' => 'mxPackages'],
    'modSystemSetting' => ['key' => 'mxpackages.block_manager_install'],
    'modCategory' => ['category' => 'mxPackages'],
];
foreach ($own as $class => $criteria) {
    $object = $transport->xpdo->getObject($class, $criteria);
    if ($object !== null && !$object->remove()) {
        $transport->xpdo->log(xPDO::LOG_LEVEL_ERROR, '[mxpackages] не удалось удалить ' . $class . ' ' . reset($criteria));
    }
}

return true;
