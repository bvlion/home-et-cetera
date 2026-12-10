<?php

declare(strict_types=1);

use Slim\App;

require_once __DIR__ . '/../vendor/autoload.php';
$logger = require __DIR__ . '/../bootstrap/logging.php';

/** @var App<null> $app */
$app = require __DIR__ . '/../bootstrap/app.php';
$app->run();
