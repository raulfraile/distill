<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

use Distill\Distill;

$distill = new Distill();
$distill->extractWithoutRootDirectory(__DIR__.'/../tests/Resources/files/file_ok_dir.tar.gz', __DIR__.'/extract');
