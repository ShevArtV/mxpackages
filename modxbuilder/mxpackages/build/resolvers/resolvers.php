<?php

return [
    'file' => [
        [
            'source' => $this->config['source_core'],
            'target' => "return MODX_CORE_PATH . 'components/';",
        ],
    ],
    'php' => [
        ['source' => $this->config['resolvers'] . 'plugin.resolver.php'],
        ['source' => $this->config['resolvers'] . 'uninstall.resolver.php'],
    ],
];
