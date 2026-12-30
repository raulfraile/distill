<?php

declare(strict_types=1);

$loader = require __DIR__.'/../vendor/autoload.php';

if (!class_exists('\\Mockery')) {
    echo "You must install the dev dependencies using:\n";
    echo "    composer install\n";
    exit(1);
}
