#!/usr/bin/env php
<?php

declare(strict_types=1);

$phar = new \Phar($argv[1], 0, basename($argv[1]));

$i = 2;
while ($i < $argc) {
    $phar->addFile($argv[$i]);

    $i++;
}
