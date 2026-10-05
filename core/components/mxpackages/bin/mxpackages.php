<?php

/**
 * mxPackages CLI: php core/components/mxpackages/bin/mxpackages.php <команда> --config=<путь>
 */

if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}

require_once dirname(__DIR__) . '/autoload.php';

exit((new \MxPackages\Cli\Application())->run(array_slice($argv, 1)));
