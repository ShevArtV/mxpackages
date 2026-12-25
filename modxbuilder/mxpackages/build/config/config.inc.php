<?php

define('COMPONENT_BUILD', false);
$root = dirname(__DIR__, 4) . '/';
$builderRoot = $root . 'modxbuilder/';

$buildConfig = [
    'real_package_name' => 'mxPackages',
    'package_name' => 'mxpackages',
    'package_version' => '1.0.4',
    'package_release' => 'beta',
    'package_table_prefix' => 'mxpackages_',
    'package_class_prefix' => 'MxPackages',
    'regenerate_schema' => false,
    'regenerate_classes' => false,
    'regenerate_maps' => false,
    'modx_root' => $root,
    'builder_root' => $builderRoot,
    'tools_root' => $builderRoot . 'tools/',
];

$componentRoot = $builderRoot . 'mxpackages/';
$buildConfig = array_merge($buildConfig, [
    'root' => $root,
    'build' => $componentRoot . 'build/',
    'resolvers' => $componentRoot . 'build/resolvers/',
    'data' => $componentRoot . 'build/data/',
    'source_core' => $root . 'core/components/mxpackages/',
    'source_assets' => $root . 'assets/components/mxpackages/',
    'source_docs' => $root . 'core/components/mxpackages/docs/',
]);

define('MODX_CORE_PATH', $root . 'core/');
define('MODX_BASE_PATH', $root);
define('MODX_BASE_URL', '/');

unset($root, $builderRoot, $componentRoot);
return $buildConfig;
