<?php declare(strict_types=1);

use Composer\Composer;

if (\PHP_VERSION_ID < 80400) {
    echo 'The BC Checker requires PHP 8.4 or newer, the installed version of the tool does not run on PHP ' . \PHP_VERSION . '.';
    exit(1);
}

require_once __DIR__ . '/../vendor/autoload.php';

if (!extension_loaded('bcmath')) {
    echo 'The BC Checker requires the bcmath extension, please install it to run the BC Checker locally.';
    exit(1);
}

if (version_compare(Composer::getVersion(), '2.2.0', '<')) {
    echo 'The BC Checker requires at least Composer 2.2.0, please update your composer version to run the BC Checker locally.';
    exit(1);
}
