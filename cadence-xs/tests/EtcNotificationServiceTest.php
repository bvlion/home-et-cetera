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
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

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
    private const DATABASE_PASSWORD = 'example_database_password';
    private const SLACK_SUCCESS = '{"ok":true,"ts":"1234567890.123456"}';
    private const SLACK_REJECTION = '{"ok":false,"error":"private Slack error"}';
    private const SLACK_FAILURE = 'Slack通知の成功を確認できませんでした。';
    private const LOG_SAVE_FAILURE = '実行ログを完了できませんでした。';

    private PDO $connection;
    private int $lastExistingExecutionId;
    private MockHandler $etcHandler;
    private MockHandler $slackHandler;
    private array $etcRequests = [];
    private array $slackRequests = [];
    private array $details = [];
    private string $newDetails;

    protected function setUp(): void
    {
        $this->connection = self::connectionFactory(self::DATABASE_PASSWORD)->create();
        self::assertSame(0, $this->connection->query('SELECT COUNT(*) FROM etc_notification_history')->fetchColumn());
        $this->lastExistingExecutionId = (int) $this->connection
            ->query('SELECT MAX(id) FROM etc_execution_log')->fetchColumn();
        $this->connection->exec(
            'INSERT INTO etc_execution_log (started_at, is_check, is_csv_acquired, exit_code, elapsed_milliseconds) '
            . 'VALUES (UTC_TIMESTAMP(6) - INTERVAL 91 DAY, 0, 1, 0, 10), '
            . '(UTC_TIMESTAMP(6) - INTERVAL 89 DAY, 0, 1, 0, 10)',
        );

        $expectedDetails = json_decode(
            file_get_contents(__DIR__ . '/fixtures/etc-usage-details.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        foreach ($expectedDetails as $name => $text) {
            $this->details[$name] = ['text' => $text, 'hash' => hash('sha256', $text)];
        }
        $this->newDetails = $this->details['latest']['text'] . "\n\n" . $this->details['middle']['text'];
        $this->etcHandler = new MockHandler();
        $this->serveEtcCsv(file_get_contents(__DIR__ . '/fixtures/etc-usage.csv'));
        $this->slackHandler = new MockHandler();
        $this->replyToSlackWith();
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

    public function testPostsNewDetailsAndSavesTheLatestHash(): void
    {
        $this->seedHistory();
        $result = $this->createService()->run();

        self::assertResult($result);
        $this->assertHistory($this->details['latest']['hash'], 3);
        $this->assertSlackPosts($this->newDetails);
        $this->assertEtcCsvRequested();
        $this->assertExecutionLog($result);
    }

    public function testEtcApiReturnsOnlyTheResultAndPreservesTheExecutionHistory(): void
    {
        $previousErrorChannel = $_ENV['ETC_SLACK_ERROR_CHANNEL_ID'] ?? null;
        $_ENV['ETC_SLACK_ERROR_CHANNEL_ID'] = '';
        try {
            $logHandler = new TestHandler();
            $logger = new Logger('test', [$logHandler]);
            $app = require __DIR__ . '/../bootstrap/app.php';
            $request = (new ServerRequestFactory())
                ->createServerRequest('POST', '/api/etc/notify')
                ->withHeader('Authorization', 'Bearer ' . $_ENV['SCHEDULER_BEARER_TOKEN']);

            $response = $app->handle($request);

            self::assertSame(500, $response->getStatusCode());
            self::assertSame('{"success":false}', (string) $response->getBody());
            $this->assertExecutionLog(
                [
                    'success' => false,
                    'failure_reason' => 'history_read 利用明細ハッシュが登録されていません。',
                    'notification_error' => 'Slackエラー通知の設定を確認できませんでした。',
                ],
                hasAcquiredCsv: false,
            );
        } finally {
            if ($previousErrorChannel === null) {
                unset($_ENV['ETC_SLACK_ERROR_CHANNEL_ID']);
            } else {
                $_ENV['ETC_SLACK_ERROR_CHANNEL_ID'] = $previousErrorChannel;
            }
        }
    }

    public function testUpdatesAnExistingHistoryEntryWhenItsHashReappears(): void
    {
        $this->seedHistory(olderHash: $this->details['latest']['hash']);
        $result = $this->createService()->run();

        self::assertResult($result);
        $this->assertHistory($this->details['latest']['hash'], 2);
        $this->assertSlackPosts($this->newDetails);
        $this->assertEtcCsvRequested();
        $this->assertExecutionLog($result);
    }

    public function testUnchangedUsageDoesNotPostOrAdvanceHistory(): void
    {
        $latestHash = $this->details['latest']['hash'];
        $this->seedHistory(latestHash: $latestHash);
        $historyBefore = $this->notificationHistory();
        $result = $this->createService()->run();

        self::assertResult($result);
        self::assertSame($historyBefore, $this->notificationHistory());
        $this->assertSlackPosts();
        $this->assertEtcCsvRequested();
        $this->assertExecutionLog($result);
    }

    public function testPostsAllDetailsWhenTheStoredHashIsOutsideTheCsv(): void
    {
        $this->seedHistory(latestHash: str_repeat('0', 64));
        $result = $this->createService()->run();

        self::assertResult($result);
        $this->assertHistory($this->details['latest']['hash'], 3);
        $this->assertSlackPosts($this->newDetails . "\n\n" . $this->details['oldest']['text']);
        $this->assertEtcCsvRequested();
        $this->assertExecutionLog($result);
    }

    public function testEmptyHistoryIsReportedBeforeRequestingCsv(): void
    {
        $result = $this->createService()->run();

        $failure = 'history_read 利用明細ハッシュが登録されていません。';
        self::assertResult($result, $failure);
        self::assertSame([], $this->notificationHistory());
        $this->assertSlackPosts(errorReasons: [$failure]);
        self::assertCount(0, $this->etcRequests);
        $this->assertExecutionLog($result, hasAcquiredCsv: false);
    }

    public function testMalformedCsvIsReportedWithoutUpdatingHistory(): void
    {
        $this->seedHistory();
        $historyBefore = $this->notificationHistory();
        $this->serveEtcCsv('private unexpected contents');
        $result = $this->createService()->run();

        $failure = 'csv_parse 利用明細CSVの見出しが確認済みの形式と一致しません。';
        self::assertResult($result, $failure);
        self::assertSame($historyBefore, $this->notificationHistory());
        $this->assertSlackPosts(errorReasons: [$failure]);
        $this->assertEtcCsvRequested();
        $this->assertExecutionLog($result, hasAcquiredCsv: false);
    }

    public static function unsuccessfulSlackReplies(): array
    {
        return [
            'rejected' => [self::SLACK_REJECTION],
            'missing message timestamp' => ['{"ok":true}'],
        ];
    }

    #[DataProvider('unsuccessfulSlackReplies')]
    public function testNewDetailsPostFailureIsReportedWithoutUpdatingHistory(string $reply): void
    {
        $this->seedHistory();
        $historyBefore = $this->notificationHistory();
        $this->replyToSlackWith($reply);
        $result = $this->createService()->run();

        self::assertResult($result, self::SLACK_FAILURE);
        self::assertSame($historyBefore, $this->notificationHistory());
        $this->assertSlackPosts($this->newDetails, [self::SLACK_FAILURE]);
        $this->assertEtcCsvRequested();
        $this->assertExecutionLog($result);
    }

    public function testCheckModeMatchesHistoryWithoutPostingOrUpdatingIt(): void
    {
        $this->seedHistory();
        $historyBefore = $this->notificationHistory();
        $result = $this->createService()->run(shouldCheck: true);

        self::assertResult($result);
        self::assertSame($historyBefore, $this->notificationHistory());
        $this->assertSlackPosts();
        $this->assertEtcCsvRequested();
        $this->assertExecutionLog($result, shouldCheck: true);
    }

    public function testCheckModeRequiresTheStoredHashInTheCsv(): void
    {
        $unmatchedHash = str_repeat('0', 64);
        $this->seedHistory(latestHash: $unmatchedHash);
        $historyBefore = $this->notificationHistory();
        $result = $this->createService()->run(shouldCheck: true);

        self::assertResult($result, 'difference 取得範囲に保存済みハッシュと一致する明細がありません。');
        self::assertSame($historyBefore, $this->notificationHistory());
        $this->assertSlackPosts();
        $this->assertEtcCsvRequested();
        $this->assertExecutionLog($result, shouldCheck: true);
    }

    public function testCheckModeValidatesTheErrorNotificationSettingsWithoutPosting(): void
    {
        $this->seedHistory();
        $historyBefore = $this->notificationHistory();
        $service = $this->createService(settings: ['ETC_SLACK_ERROR_CHANNEL_ID' => '']);
        $result = $service->run(shouldCheck: true);

        self::assertResult($result, 'slack Slack通知の設定を確認できませんでした。');
        self::assertSame($historyBefore, $this->notificationHistory());
        $this->assertSlackPosts();
        $this->assertEtcCsvRequested();
        $this->assertExecutionLog($result, shouldCheck: true);
    }

    public function testDatabaseConnectionFailureIsReportedWithoutAnExecutionLog(): void
    {
        $this->seedHistory();
        $historyBefore = $this->notificationHistory();
        $logHandler = new TestHandler();
        $service = $this->createService(
            databasePassword: 'incorrect-example-password',
            logHandler: $logHandler,
        );
        $result = $service->run();

        $failure = 'データベースに接続できませんでした。';
        self::assertResult($result, $failure);
        self::assertSame($historyBefore, $this->notificationHistory());
        $this->assertSlackPosts(errorReasons: [$failure]);
        self::assertCount(0, $this->etcRequests);
        $this->assertRetainedLogsOnly(2);
        $records = $logHandler->getRecords();
        self::assertCount(1, $records);
        self::assertInstanceOf(PDOException::class, $records[0]->context['exception']->getPrevious());
    }

    public function testCheckModeDoesNotPostOnDatabaseConnectionFailure(): void
    {
        $this->seedHistory();
        $historyBefore = $this->notificationHistory();
        $service = $this->createService(databasePassword: 'incorrect-example-password');
        $result = $service->run(shouldCheck: true);

        self::assertResult($result, 'データベースに接続できませんでした。');
        self::assertSame($historyBefore, $this->notificationHistory());
        $this->assertSlackPosts();
        self::assertCount(0, $this->etcRequests);
        $this->assertRetainedLogsOnly(2);
    }

    public function testHistoryReadFailureIsReportedBeforeRequestingCsv(): void
    {
        $this->seedHistory();
        $historyBefore = $this->notificationHistory();
        $this->connection->exec('RENAME TABLE etc_notification_history TO example_etc_history_unavailable');
        try {
            $result = $this->createService()->run();
        } finally {
            $this->connection->exec('RENAME TABLE example_etc_history_unavailable TO etc_notification_history');
        }

        $failure = '利用明細ハッシュを読み込めませんでした。';
        self::assertResult($result, $failure);
        self::assertSame($historyBefore, $this->notificationHistory());
        $this->assertSlackPosts(errorReasons: [$failure]);
        self::assertCount(0, $this->etcRequests);
        $this->assertExecutionLog($result, hasAcquiredCsv: false);
    }

    public static function errorNotificationReplies(): array
    {
        return [
            'acknowledged' => [self::SLACK_SUCCESS, null],
            'rejected' => ['{"ok":false}', 'Slackエラー通知の成功を確認できませんでした。'],
        ];
    }

    #[DataProvider('errorNotificationReplies')]
    public function testHistoryWriteFailureReportsTheErrorAfterTheOriginalPost(
        string $errorReply,
        ?string $notificationError,
    ): void {
        $this->seedHistory();
        $historyBefore = $this->notificationHistory();
        $this->replyToSlackWith(self::SLACK_SUCCESS, $errorReply);
        $this->connection->exec(
            "CREATE TRIGGER example_etc_fail_hash_save BEFORE INSERT ON etc_notification_history "
            . "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'private hash write failure'",
        );
        try {
            $result = $this->createService()->run();
        } finally {
            $this->connection->exec('DROP TRIGGER example_etc_fail_hash_save');
        }

        $failure = 'Slack通知後に利用明細ハッシュを保存できませんでした。';
        self::assertResult($result, $failure, $notificationError);
        self::assertSame($historyBefore, $this->notificationHistory());
        $this->assertSlackPosts($this->newDetails, [$failure]);
        $this->assertEtcCsvRequested();
        $this->assertExecutionLog($result);
    }

    public function testExpiredLogDeletionFailureIsReportedBeforeRequestingCsv(): void
    {
        $this->seedHistory();
        $historyBefore = $this->notificationHistory();
        $this->connection->exec(
            "CREATE TRIGGER example_etc_fail_log_delete BEFORE DELETE ON etc_execution_log "
            . "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'private log deletion failure'",
        );
        try {
            $result = $this->createService()->run();
        } finally {
            $this->connection->exec('DROP TRIGGER example_etc_fail_log_delete');
        }

        $failure = '期限切れの実行ログを削除できませんでした。';
        self::assertResult($result, $failure);
        self::assertSame($historyBefore, $this->notificationHistory());
        $this->assertSlackPosts(errorReasons: [$failure]);
        self::assertCount(0, $this->etcRequests);
        $this->assertExecutionLog($result, hasAcquiredCsv: false, retainedLogCount: 2);
    }

    public function testLogWriteFailureIsReportedAfterTheHashHasBeenSaved(): void
    {
        $this->seedHistory();
        $result = $this->runWithLogWriteFailure();

        self::assertResult($result, self::LOG_SAVE_FAILURE);
        $this->assertHistory($this->details['latest']['hash'], 3);
        $this->assertSlackPosts($this->newDetails, [self::LOG_SAVE_FAILURE]);
        $this->assertEtcCsvRequested();
        $this->assertRetainedLogsOnly(1);
    }

    public function testCheckModeDoesNotPostOnLogWriteFailure(): void
    {
        $this->seedHistory();
        $historyBefore = $this->notificationHistory();
        $result = $this->runWithLogWriteFailure(shouldCheck: true);

        self::assertResult($result, self::LOG_SAVE_FAILURE);
        self::assertSame($historyBefore, $this->notificationHistory());
        $this->assertSlackPosts();
        $this->assertEtcCsvRequested();
        $this->assertRetainedLogsOnly(1);
    }

    public function testLogWriteFailureAfterSlackFailureReportsBothAndKeepsTheFirstFailure(): void
    {
        $this->seedHistory();
        $historyBefore = $this->notificationHistory();
        $this->replyToSlackWith(self::SLACK_REJECTION);
        $result = $this->runWithLogWriteFailure();

        self::assertResult($result, self::SLACK_FAILURE);
        self::assertSame($historyBefore, $this->notificationHistory());
        $this->assertSlackPosts($this->newDetails, [self::SLACK_FAILURE, self::LOG_SAVE_FAILURE]);
        $this->assertEtcCsvRequested();
        $this->assertRetainedLogsOnly(1);
    }

    public function testDeletesOnlyExecutionLogsOlderThanNinetyDays(): void
    {
        $this->seedHistory();
        $historyBefore = $this->notificationHistory();
        $logsBefore = $this->executionLogs();
        self::assertCount(2, $logsBefore);

        $timestamp = (int) $this->connection->query('SELECT UNIX_TIMESTAMP()')->fetchColumn();
        $this->connection->exec('SET timestamp = ' . $timestamp);
        try {
            $this->connection->exec(
                <<<'SQL'
                    INSERT INTO etc_execution_log (
                        started_at, is_check, is_csv_acquired, exit_code, elapsed_milliseconds
                    ) VALUES
                        (UTC_TIMESTAMP(6) - INTERVAL 90 DAY - INTERVAL 1 MICROSECOND, 0, 1, 0, 11),
                        (UTC_TIMESTAMP(6) - INTERVAL 90 DAY, 0, 1, 0, 12),
                        (UTC_TIMESTAMP(6) - INTERVAL 90 DAY + INTERVAL 1 MICROSECOND, 0, 1, 0, 13)
                    SQL,
            );
            $boundaryLogs = array_slice($this->executionLogs(), count($logsBefore));
            self::assertCount(3, $boundaryLogs);

            (new EtcNotificationRepository($this->connection))->deleteExpiredExecutions();

            self::assertSame([$logsBefore[1], $boundaryLogs[1], $boundaryLogs[2]], $this->executionLogs());
            self::assertSame($historyBefore, $this->notificationHistory());
        } finally {
            $this->connection->exec('SET timestamp = 0');
        }
    }

    private static function connectionFactory(string $password): ConnectionFactory
    {
        return new ConnectionFactory(
            $_ENV['TEST_DB_HOST'] ?? $_SERVER['TEST_DB_HOST'] ?? 'database',
            '3306',
            'example_database',
            'example_database_user',
            $password,
        );
    }

    private function seedHistory(?string $latestHash = null, ?string $olderHash = null): void
    {
        $statement = $this->connection->prepare(
            <<<'SQL'
                INSERT INTO etc_notification_history (usage_hash, notified_at)
                VALUES (:latest_hash, '2024-01-01 02:00:00'), (:older_hash, '2023-01-01 01:00:00')
                SQL,
        );
        $statement->execute([
            'latest_hash' => $latestHash ?? $this->details['oldest']['hash'],
            'older_hash' => $olderHash ?? str_repeat('a', 64),
        ]);
    }

    private function serveEtcCsv(string $csv): void
    {
        $loginForm = <<<'HTML'
            <form name="frm">
                <input name="risLoginId"><input type="password" name="risPassword">
                <input type="hidden" name="p" value="example">
                <input type="button" name="focusTarget"
                    onclick="submitPage('frm','/etc/R?funccode=1013000000&nextfunc=1013000000');">
            </form>
            HTML;
        $this->etcHandler->reset();
        $this->etcHandler->append(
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
            new Response(200, ['Content-Type' => 'text/csv'], mb_convert_encoding($csv, 'SJIS', 'UTF-8')),
        );
    }

    private function replyToSlackWith(string ...$replies): void
    {
        $this->slackHandler->reset();
        foreach (array_pad($replies, 3, self::SLACK_SUCCESS) as $reply) {
            $this->slackHandler->append(new Response(200, [], $reply));
        }
    }

    private function createService(
        array $settings = [],
        string $databasePassword = self::DATABASE_PASSWORD,
        ?TestHandler $logHandler = null,
    ): EtcNotificationService {
        $etcTransport = HandlerStack::create($this->etcHandler);
        $etcTransport->push(Middleware::history($this->etcRequests));
        $slackTransport = HandlerStack::create($this->slackHandler);
        $slackTransport->push(Middleware::history($this->slackRequests));

        return new EtcNotificationService(
            self::connectionFactory($databasePassword),
            new EtcCsvClient(new Client(['handler' => $etcTransport])),
            new SlackClient(new Client(['handler' => $slackTransport]), 'example-token'),
            $settings + self::SETTINGS,
            new Logger('test', [$logHandler ?? new TestHandler()]),
        );
    }

    private function runWithLogWriteFailure(bool $shouldCheck = false): array
    {
        $this->connection->exec(
            "CREATE TRIGGER example_etc_fail_log_save BEFORE INSERT ON etc_execution_log "
            . "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'private log write failure'",
        );
        try {
            return $this->createService()->run($shouldCheck);
        } finally {
            $this->connection->exec('DROP TRIGGER example_etc_fail_log_save');
        }
    }

    private static function assertResult(
        array $result,
        ?string $failureReason = null,
        ?string $notificationError = null,
    ): void {
        self::assertSame($failureReason === null, $result['success']);
        self::assertSame($failureReason, $result['failure_reason']);
        self::assertSame($notificationError, $result['notification_error']);
    }

    private function assertHistory(string $hash, int $count): void
    {
        $repository = new EtcNotificationRepository($this->connection);
        self::assertSame($hash, $repository->findLatestHash());
        $historyCount = $this->connection->query('SELECT COUNT(*) FROM etc_notification_history')->fetchColumn();
        self::assertSame($count, $historyCount);
    }

    private function notificationHistory(): array
    {
        return $this->connection
            ->query('SELECT usage_hash, notified_at FROM etc_notification_history ORDER BY usage_hash')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    private function assertEtcCsvRequested(): void
    {
        self::assertCount(4, $this->etcRequests);
        self::assertSame('cadence-xs', $this->etcRequests[0]['request']->getHeaderLine('User-Agent'));
        self::assertSame('session=example', $this->etcRequests[1]['request']->getHeaderLine('Cookie'));
        self::assertStringContainsString(
            'risPassword=example-password',
            (string) $this->etcRequests[1]['request']->getBody(),
        );
        self::assertSame('GET', $this->etcRequests[2]['request']->getMethod());
        self::assertSame('', (string) $this->etcRequests[2]['request']->getBody());
        self::assertSame(75.0, $this->etcRequests[0]['options']['timeout']);
    }

    private function assertSlackPosts(?string $successDetails = null, array $errorReasons = []): void
    {
        $expectedPosts = [];
        if ($successDetails !== null) {
            $expectedPosts[] = [
                'channel' => 'C0000000001',
                'text' => "明細のサンプル\n\n" . $successDetails,
                'username' => 'Example ETC',
                'icon_url' => 'https://example.test/notification.png',
            ];
        }
        foreach ($errorReasons as $reason) {
            $expectedPosts[] = [
                'channel' => 'C0000000002',
                'text' => "エラーのサンプル\n\n" . $reason,
                'username' => 'Example ETC',
                'icon_url' => 'https://example.test/error.png',
            ];
        }

        self::assertCount(count($expectedPosts), $this->slackRequests);
        foreach ($expectedPosts as $index => $post) {
            $request = $this->slackRequests[$index]['request'];
            self::assertSame('https://slack.com/api/chat.postMessage', (string) $request->getUri());
            self::assertSame($post, json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR));
        }
    }

    private function assertExecutionLog(
        array $result,
        bool $hasAcquiredCsv = true,
        bool $shouldCheck = false,
        int $retainedLogCount = 1,
    ): void {
        $logs = $this->executionLogs();
        self::assertCount($retainedLogCount + 1, $logs);
        self::assertSame(10, $logs[0]['elapsed_milliseconds']);

        $log = $logs[$retainedLogCount];
        self::assertSame((int) $shouldCheck, $log['is_check']);
        self::assertSame((int) $hasAcquiredCsv, $log['is_csv_acquired']);
        self::assertSame($result['success'] ? 0 : 1, $log['exit_code']);
        self::assertSame($result['failure_reason'], $log['failure_reason']);
        self::assertSame($result['notification_error'], $log['notification_error']);
        self::assertIsInt($log['elapsed_milliseconds']);
    }

    private function assertRetainedLogsOnly(int $retainedLogCount): void
    {
        $logs = $this->executionLogs();
        self::assertCount($retainedLogCount, $logs);
        self::assertSame(10, $logs[0]['elapsed_milliseconds']);
    }

    private function executionLogs(): array
    {
        $statement = $this->connection->prepare('SELECT * FROM etc_execution_log WHERE id > :id ORDER BY id');
        $statement->execute(['id' => $this->lastExistingExecutionId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
}
