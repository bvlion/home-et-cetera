<?php

declare(strict_types=1);

use Bvlion\CadenceXs\Slack\SlackConnectivityCheckCommand;
use Dotenv\Dotenv;
use GuzzleHttp\Client;

require_once __DIR__ . '/../vendor/autoload.php';
$logger = require __DIR__ . '/../bootstrap/logging.php';

$dotenv = Dotenv::createImmutable(dirname(__DIR__));
$dotenv->safeLoad();

$botToken = $_ENV['SLACK_BOT_TOKEN']
    ?? $_SERVER['SLACK_BOT_TOKEN']
    ?? null;
$channelId = $_ENV['SLACK_TEST_CHANNEL_ID']
    ?? $_SERVER['SLACK_TEST_CHANNEL_ID']
    ?? null;

try {
    (new SlackConnectivityCheckCommand(
        new Client(),
    ))->run($botToken, $channelId);
} catch (RuntimeException $exception) {
    $logger->error('Slack connectivity check failed.', ['exception' => $exception]);
    exit(1);
}
