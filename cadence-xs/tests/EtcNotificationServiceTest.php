<?php

declare(strict_types=1);

namespace Bvlion\CadenceXs\Tests;

use Bvlion\CadenceXs\Database\ConnectionFactory;
use Bvlion\CadenceXs\Etc\EtcCsvClient;
use Bvlion\CadenceXs\Etc\EtcNotificationRepository;
use Bvlion\CadenceXs\Etc\EtcNotificationService;
use Bvlion\CadenceXs\Slack\SlackClient;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EtcNotificationServiceTest extends TestCase
{
    private const SETTINGS = [
        'ETC_USER_ID' => 'example-user',
        'ETC_PASSWORD' => 'example-password',
        'ETC_SLACK_USERNAME' => 'Example ETC',
        'ETC_SLACK_SUCCESS_CHANNEL_ID' => 'C0000000001',
        'ETC_SLACK_SUCCESS_ICON_URL' => 'https://example.test/notification.png',
        'ETC_SLACK_ERROR_CHANNEL_ID' => 'C0000000002',
        'ETC_SLACK_ERROR_ICON_URL' => 'https://example.test/error.png',
        'ETC_SLACK_SUCCESS_TEMPLATE' => "明細のサンプル\n\n{details}",
        'ETC_SLACK_ERROR_TEMPLATE' => "エラーのサンプル\n\n{reason}",
    ];

    private PDO $connection;
    private ConnectionFactory $connectionFactory;
    private int $lastExistingExecutionId;

    protected function setUp(): void
    {
        $this->connectionFactory = new ConnectionFactory(
            $_ENV['TEST_DB_HOST'] ?? $_SERVER['TEST_DB_HOST'] ?? 'database',
            '3306',
            'example_database',
            'example_database_user',
            'example_database_password',
        );
        $this->connection = $this->connectionFactory->create();
        self::assertSame(0, $this->connection->query('SELECT COUNT(*) FROM etc_notification_history')->fetchColumn());
        $this->lastExistingExecutionId = (int) $this->connection
            ->query('SELECT MAX(id) FROM etc_execution_log')->fetchColumn();
    }

    protected function tearDown(): void
    {
        if (!isset($this->lastExistingExecutionId)) {
            return;
        }

        $this->connection->exec('DELETE FROM etc_notification_history');
        $statement = $this->connection->prepare('DELETE FROM etc_execution_log WHERE id > :id');
        $statement->execute(['id' => $this->lastExistingExecutionId]);
    }

    public static function outcomes(): iterable
    {
        $fixture = json_decode(
            file_get_contents(__DIR__ . '/fixtures/etc-usage-details.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $oldest = $fixture['details']['oldest'];
        $middle = $fixture['details']['middle'];
        $latest = $fixture['details']['latest'];
        $unmatchedHash = str_repeat('0', 64);

        $successDestination = ['channel' => 'C0000000001', 'icon_url' => 'https://example.test/notification.png'];
        $errorDestination = ['channel' => 'C0000000002', 'icon_url' => 'https://example.test/error.png'];
        $newDetailsText = "明細のサンプル\n\n" . $latest['text'] . "\n\n" . $middle['text'];
        $newDetails = $successDestination + ['text' => $newDetailsText];
        $allDetails = $successDestination + ['text' => $newDetailsText . "\n\n" . $oldest['text']];
        $errorPrefix = "エラーのサンプル\n\n";

        $slackRejection = '{"ok":false,"error":"private Slack error"}';
        $slackFailure = 'Slack通知の成功を確認できませんでした。';
        $hashSaveFailure = 'Slack通知後に利用明細ハッシュを保存できませんでした。';
        $logSaveFailure = '実行ログを完了できませんでした。';
        $connectionFailure = 'データベースに接続できませんでした。';
        $emptyHistoryFailure = 'history_read 移行元の利用明細ハッシュが登録されていません。';
        $invalidCsvFailure = 'csv_parse 利用明細CSVの見出しが確認済みの形式と一致しません。';
        $historyReadFailure = '利用明細ハッシュを読み込めませんでした。';
        $expiryDeletionFailure = '期限切れの実行ログを削除できませんでした。';

        $slackFailurePost = $errorDestination + ['text' => $errorPrefix . $slackFailure];
        $hashSaveFailurePost = $errorDestination + ['text' => $errorPrefix . $hashSaveFailure];
        $logSaveFailurePost = $errorDestination + ['text' => $errorPrefix . $logSaveFailure];

        $denyHashSave = [
            'setup' => "CREATE TRIGGER example_etc_fail_hash_save BEFORE INSERT ON etc_notification_history "
                . "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'private hash write failure'",
            'cleanup' => 'DROP TRIGGER example_etc_fail_hash_save',
        ];
        $denyLogSave = [
            'setup' => "CREATE TRIGGER example_etc_fail_log_save BEFORE INSERT ON etc_execution_log "
                . "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'private log write failure'",
            'cleanup' => 'DROP TRIGGER example_etc_fail_log_save',
        ];
        $disconnected = ['databasePassword' => 'incorrect-example-password'];
        $connectionFailureResult = [
            'failureReason' => $connectionFailure,
            'shouldRequestCsv' => false,
            'hasAcquiredCsv' => false,
            'retainedLogCount' => 2,
            'hasWrittenExecution' => false,
        ];

        $defaultConditions = [
            'shouldCheck' => false,
            'originalHash' => $oldest['hash'],
            'olderHash' => str_repeat('a', 64),
            'csv' => $fixture['csv'],
            'settings' => [],
            'slackReplies' => [],
            'databasePassword' => null,
            'databaseFailure' => null,
        ];
        $defaultExpected = [
            'failureReason' => null,
            'notificationError' => null,
            'latestHash' => $oldest['hash'],
            'historyCount' => 2,
            'shouldRequestCsv' => true,
            'hasAcquiredCsv' => true,
            'notifications' => [],
            'retainedLogCount' => 1,
            'hasWrittenExecution' => true,
        ];
        $cases = [
            'new details' => [
                [],
                ['latestHash' => $latest['hash'], 'historyCount' => 3, 'notifications' => [$newDetails]],
            ],
            'previous hash returns' => [
                ['olderHash' => $latest['hash']],
                ['latestHash' => $latest['hash'], 'notifications' => [$newDetails]],
            ],
            'no new details' => [
                ['originalHash' => $latest['hash']],
                ['latestHash' => $latest['hash']],
            ],
            'hash missing from CSV' => [
                ['originalHash' => $unmatchedHash],
                ['latestHash' => $latest['hash'], 'historyCount' => 3, 'notifications' => [$allDetails]],
            ],
            'empty history' => [
                ['originalHash' => null],
                [
                    'failureReason' => $emptyHistoryFailure,
                    'latestHash' => null,
                    'historyCount' => 0,
                    'shouldRequestCsv' => false,
                    'hasAcquiredCsv' => false,
                    'notifications' => [$errorDestination + ['text' => $errorPrefix . $emptyHistoryFailure]],
                ],
            ],
            'Slack rejection' => [
                ['slackReplies' => [$slackRejection]],
                ['failureReason' => $slackFailure, 'notifications' => [$newDetails, $slackFailurePost]],
            ],
            'unexpected Slack reply' => [
                ['slackReplies' => ['{"ok":true}']],
                ['failureReason' => $slackFailure, 'notifications' => [$newDetails, $slackFailurePost]],
            ],
            'malformed CSV' => [
                ['csv' => 'private unexpected contents'],
                [
                    'failureReason' => $invalidCsvFailure,
                    'hasAcquiredCsv' => false,
                    'notifications' => [$errorDestination + ['text' => $errorPrefix . $invalidCsvFailure]],
                ],
            ],
            'check matches' => [
                ['shouldCheck' => true],
                [],
            ],
            'check hash missing from CSV' => [
                ['shouldCheck' => true, 'originalHash' => $unmatchedHash],
                [
                    'failureReason' => 'difference 取得範囲に保存済みハッシュと一致する明細がありません。',
                    'latestHash' => $unmatchedHash,
                ],
            ],
            'check Slack settings' => [
                ['shouldCheck' => true, 'settings' => ['ETC_SLACK_ERROR_CHANNEL_ID' => '']],
                ['failureReason' => 'slack Slack通知の設定を確認できませんでした。'],
            ],
            'hash save fails after Slack success' => [
                ['databaseFailure' => $denyHashSave],
                ['failureReason' => $hashSaveFailure, 'notifications' => [$newDetails, $hashSaveFailurePost]],
            ],
            'hash save and error post fail' => [
                ['databaseFailure' => $denyHashSave, 'slackReplies' => [1 => '{"ok":false}']],
                [
                    'failureReason' => $hashSaveFailure,
                    'notificationError' => 'Slackエラー通知の成功を確認できませんでした。',
                    'notifications' => [$newDetails, $hashSaveFailurePost],
                ],
            ],
            'database connection fails' => [
                $disconnected,
                ['notifications' => [$errorDestination + ['text' => $errorPrefix . $connectionFailure]]]
                    + $connectionFailureResult,
            ],
            'check database connection fails' => [
                ['shouldCheck' => true] + $disconnected,
                $connectionFailureResult,
            ],
            'history read fails' => [
                [
                    'databaseFailure' => [
                        'setup' => 'RENAME TABLE etc_notification_history TO example_etc_history_unavailable',
                        'cleanup' => 'RENAME TABLE example_etc_history_unavailable TO etc_notification_history',
                    ],
                ],
                [
                    'failureReason' => $historyReadFailure,
                    'shouldRequestCsv' => false,
                    'hasAcquiredCsv' => false,
                    'notifications' => [$errorDestination + ['text' => $errorPrefix . $historyReadFailure]],
                ],
            ],
            'expiry deletion fails' => [
                [
                    'databaseFailure' => [
                        'setup' => "CREATE TRIGGER example_etc_fail_log_delete BEFORE DELETE ON etc_execution_log "
                            . "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'private log deletion failure'",
                        'cleanup' => 'DROP TRIGGER example_etc_fail_log_delete',
                    ],
                ],
                [
                    'failureReason' => $expiryDeletionFailure,
                    'shouldRequestCsv' => false,
                    'hasAcquiredCsv' => false,
                    'retainedLogCount' => 2,
                    'notifications' => [$errorDestination + ['text' => $errorPrefix . $expiryDeletionFailure]],
                ],
            ],
            'execution log save fails' => [
                ['databaseFailure' => $denyLogSave],
                [
                    'failureReason' => $logSaveFailure,
                    'latestHash' => $latest['hash'],
                    'historyCount' => 3,
                    'hasWrittenExecution' => false,
                    'notifications' => [$newDetails, $logSaveFailurePost],
                ],
            ],
            'check execution log save fails' => [
                ['shouldCheck' => true, 'databaseFailure' => $denyLogSave],
                ['failureReason' => $logSaveFailure, 'hasWrittenExecution' => false],
            ],
            'Slack post and log save fail' => [
                ['slackReplies' => [$slackRejection], 'databaseFailure' => $denyLogSave],
                [
                    'failureReason' => $slackFailure,
                    'hasWrittenExecution' => false,
                    'notifications' => [$newDetails, $slackFailurePost, $logSaveFailurePost],
                ],
            ],
        ];

        foreach ($cases as $name => [$conditions, $expected]) {
            yield $name => [$conditions + $defaultConditions, $expected + $defaultExpected];
        }
    }

    #[DataProvider('outcomes')]
    public function testHistoryAndExecutionLog(array $conditions, array $expected): void
    {
        $repository = new EtcNotificationRepository($this->connection);
        if ($conditions['originalHash'] !== null) {
            $historyStatement = $this->connection->prepare(
                <<<'SQL'
                    INSERT INTO etc_notification_history (usage_hash, notified_at)
                    VALUES (:original_hash, '2024-01-01 02:00:00'), (:older_hash, '2023-01-01 01:00:00')
                    SQL,
            );
            $historyStatement->execute([
                'original_hash' => $conditions['originalHash'],
                'older_hash' => $conditions['olderHash'],
            ]);
        }

        $this->connection->exec(
            'INSERT INTO etc_execution_log (started_at, is_check, is_csv_acquired, exit_code, elapsed_milliseconds) '
            . 'VALUES (UTC_TIMESTAMP(6) - INTERVAL 91 DAY, 0, 1, 0, 10), '
            . '(UTC_TIMESTAMP(6) - INTERVAL 89 DAY, 0, 1, 0, 10)',
        );

        $loginForm = <<<'HTML'
                <form name="frm">
                    <input name="risLoginId"><input type="password" name="risPassword">
                    <input type="hidden" name="p" value="example">
                    <input type="button" name="focusTarget"
                        onclick="submitPage('frm','/etc/R?funccode=1013000000&nextfunc=1013000000');">
                </form>
                HTML;
        $etcTransport = HandlerStack::create(new MockHandler([
            new Response(
                200,
                ['Content-Type' => 'text/html; charset=UTF-8', 'Set-Cookie' => 'session=example'],
                $loginForm,
            ),
            new Response(302, ['Location' => '/signed-in']),
            new Response(
                200,
                ['Content-Type' => 'text/html; charset=UTF-8'],
                '<a href="/logout">ログアウト</a><form name="frm"></form>',
            ),
            new Response(200, ['Content-Type' => 'text/csv'], mb_convert_encoding($conditions['csv'], 'SJIS', 'UTF-8')),
        ]));
        $etcRequests = [];
        $etcTransport->push(Middleware::history($etcRequests));

        $slackReplies = array_replace(
            array_fill(0, 3, '{"ok":true,"ts":"1234567890.123456"}'),
            $conditions['slackReplies'],
        );
        $slackResponses = [];
        foreach ($slackReplies as $reply) {
            $slackResponses[] = new Response(200, [], $reply);
        }
        $slackTransport = HandlerStack::create(new MockHandler($slackResponses));
        $slackRequests = [];
        $slackTransport->push(Middleware::history($slackRequests));

        $databasePassword = $conditions['databasePassword'];
        $connectionFactory = $databasePassword === null ? $this->connectionFactory : new ConnectionFactory(
            $_ENV['TEST_DB_HOST'] ?? $_SERVER['TEST_DB_HOST'] ?? 'database',
            '3306',
            'example_database',
            'example_database_user',
            $databasePassword,
        );
        $service = new EtcNotificationService(
            $connectionFactory,
            new EtcCsvClient(new Client(['handler' => $etcTransport])),
            new SlackClient(new Client(['handler' => $slackTransport]), 'example-token'),
            $conditions['settings'] + self::SETTINGS,
        );

        $databaseFailure = $conditions['databaseFailure'];
        if ($databaseFailure !== null) {
            $this->connection->exec($databaseFailure['setup']);
        }
        try {
            $result = $service->run($conditions['shouldCheck']);
        } finally {
            if ($databaseFailure !== null) {
                $this->connection->exec($databaseFailure['cleanup']);
            }
        }

        self::assertSame($expected['failureReason'] === null, $result['success']);
        self::assertSame($expected['failureReason'], $result['failure_reason']);
        self::assertSame($expected['notificationError'], $result['notification_error']);
        self::assertSame($expected['latestHash'], $repository->findLatestHash());
        self::assertSame(
            $expected['historyCount'],
            $this->connection->query('SELECT COUNT(*) FROM etc_notification_history')->fetchColumn(),
        );
        self::assertCount($expected['shouldRequestCsv'] ? 4 : 0, $etcRequests);
        if ($expected['shouldRequestCsv']) {
            self::assertSame('session=example', $etcRequests[1]['request']->getHeaderLine('Cookie'));
            self::assertStringContainsString(
                'risPassword=example-password',
                (string) $etcRequests[1]['request']->getBody(),
            );
            self::assertSame('GET', $etcRequests[2]['request']->getMethod());
            self::assertSame('', (string) $etcRequests[2]['request']->getBody());
            self::assertSame(75.0, $etcRequests[0]['options']['timeout']);
        }

        self::assertCount(count($expected['notifications']), $slackRequests);
        foreach ($expected['notifications'] as $index => $notification) {
            $request = $slackRequests[$index]['request'];
            self::assertSame('https://slack.com/api/chat.postMessage', (string) $request->getUri());
            self::assertSame([
                'channel' => $notification['channel'],
                'text' => $notification['text'],
                'username' => 'Example ETC',
                'icon_url' => $notification['icon_url'],
            ], json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR));
        }

        $statement = $this->connection->prepare('SELECT * FROM etc_execution_log WHERE id > :id ORDER BY id');
        $statement->execute(['id' => $this->lastExistingExecutionId]);
        $logs = $statement->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount($expected['retainedLogCount'] + (int) $expected['hasWrittenExecution'], $logs);
        self::assertSame(10, $logs[0]['elapsed_milliseconds']);
        if ($expected['hasWrittenExecution']) {
            $log = $logs[$expected['retainedLogCount']];
            self::assertSame((int) $conditions['shouldCheck'], $log['is_check']);
            self::assertSame((int) $expected['hasAcquiredCsv'], $log['is_csv_acquired']);
            self::assertSame($expected['failureReason'] === null ? 0 : 1, $log['exit_code']);
            self::assertSame($expected['failureReason'], $log['failure_reason']);
            self::assertSame($expected['notificationError'], $log['notification_error']);
            self::assertIsInt($log['elapsed_milliseconds']);
        }
    }
}
