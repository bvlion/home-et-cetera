<?php

declare(strict_types=1);

use Bvlion\CadenceXs\Database\ConnectionFactory;
use Bvlion\CadenceXs\Etc\EtcCsvClient;
use Bvlion\CadenceXs\Etc\EtcNotificationService;
use Bvlion\CadenceXs\Slack\SlackClient;
use GuzzleHttp\Client;

$etcEnvironmentVariables = [
    'ETC_USER_ID',
    'ETC_PASSWORD',
    'ETC_SLACK_USERNAME',
    'ETC_SLACK_SUCCESS_CHANNEL_ID',
    'ETC_SLACK_SUCCESS_ICON_URL',
    'ETC_SLACK_ERROR_CHANNEL_ID',
    'ETC_SLACK_ERROR_ICON_URL',
    'ETC_DETAIL_TEMPLATE',
    'ETC_SLACK_SUCCESS_TEMPLATE',
    'ETC_SLACK_ERROR_TEMPLATE',
];
$etcSettings = [];
foreach ($etcEnvironmentVariables as $setting) {
    $etcSettings[$setting] = $_ENV[$setting] ?? $_SERVER[$setting] ?? '';
}

$databaseConfiguration = $configuration['database'];
$etcConnectionFactory = new ConnectionFactory(
    $databaseConfiguration['host'],
    $databaseConfiguration['port'],
    $databaseConfiguration['name'],
    $databaseConfiguration['user'],
    $databaseConfiguration['password'],
);

return new EtcNotificationService(
    $etcConnectionFactory,
    new EtcCsvClient(new Client()),
    new SlackClient(new Client(), $configuration['slack']['bot_token']),
    $etcSettings,
);
