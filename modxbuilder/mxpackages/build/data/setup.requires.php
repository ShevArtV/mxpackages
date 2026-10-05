<?php
/**
 * Зависимости пакета: `remove` пишет миграцию удаления через mxMigrations.
 * Версия mxMigrations не ограничена: MigrationWriter есть с первой сборки (1.0.0-beta),
 * а предрелиз не проходит ограничение вида >=1.0.0.
 */

return [
    'php' => '>=7.4',
    'mxmigrations' => '*',
];
