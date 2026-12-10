<?php

declare(strict_types=1);

use Bvlion\CadenceXs\Mail\ImapConnectivityCheckCommand;
use Dotenv\Dotenv;

require_once __DIR__ . '/../vendor/autoload.php';
$logger = require __DIR__ . '/../bootstrap/logging.php';

try {
    $dotenv = Dotenv::createImmutable(dirname(__DIR__));
    $dotenv->safeLoad();

    (new ImapConnectivityCheckCommand())->run(
        $_ENV['IMAP_HOST'] ?? $_SERVER['IMAP_HOST'] ?? null,
        $_ENV['IMAP_PORT'] ?? $_SERVER['IMAP_PORT'] ?? null,
        $_ENV['IMAP_USERNAME'] ?? $_SERVER['IMAP_USERNAME'] ?? null,
        $_ENV['IMAP_PASSWORD'] ?? $_SERVER['IMAP_PASSWORD'] ?? null,
        logger: $logger,
    );
} catch (Throwable $exception) {
    $logger->error('IMAP connectivity check failed.', ['exception' => $exception]);
    exit(1);
}
