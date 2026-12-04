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
    private const DETAIL_TEMPLATE = "開始 {entry}\n終了 {exit}\n金額 {amount}\n";
    private const OLD_DETAIL = "開始 2026/01/01 12:00 = 架空入口\n終了 2026/01/01 13:00 = 架空出口\n金額 1,234 円\n";
    private const MIDDLE_DETAIL = "開始 \n終了 2026/01/02 11:00 = 架空出口\n金額 \n";
    private const NEW_DETAIL = "開始  = \n終了 2026/01/02 13:00 = 架空,出口\n金額  円\n";
    private const HEADER = '利用年月日（自）,時分（自）,利用年月日（至）,時分（至）,利用ＩＣ（自）,利用ＩＣ（至）,'
        . "割引前料金,ＥＴＣ割引額,通行料金,還元額適用料金,後納料金,車種,車両番号,ＥＣカード番号,備考\r\n";
    private const ROWS = "2026/01/01,12:00,2026/01/01,13:00,架空入口,架空出口,,,1234,,,,,,\r\n"
        . ",,2026/01/02,11:00,,架空出口,,,,,,,,,\r\n"
        . ",,2026/01/02,13:00,\"\",\"架空,出口\",,,\"\",,,,,,\r\n";
    private const SETTINGS = [
        'ETC_USER_ID' => 'example-user',
        'ETC_PASSWORD' => 'example-password',
        'ETC_SLACK_USERNAME' => 'Example ETC',
        'ETC_SLACK_SUCCESS_CHANNEL_ID' => 'C0000000001',
        'ETC_SLACK_SUCCESS_ICON_URL' => 'https://example.test/notification.png',
        'ETC_SLACK_ERROR_CHANNEL_ID' => 'C0000000002',
        'ETC_SLACK_ERROR_ICON_URL' => 'https://example.test/error.png',
        'ETC_DETAIL_TEMPLATE' => self::DETAIL_TEMPLATE,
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

    public static function outcomes(): array
    {
        return [
            'new details' => ['new', false, true, true, ['success'], true],
            'no new details' => ['unchanged', false, true, true, [], false],
            'Slack rejection' => ['rejection', false, false, true, ['success'], false],
            'unexpected Slack reply' => ['invalid Slack reply', false, false, true, ['success'], false],
            'malformed CSV' => ['invalid CSV', false, false, false, ['error'], false],
            'check matches' => ['new', true, true, true, [], false],
            'check hash missing from CSV' => ['unmatched', true, false, true, [], false],
            'check Slack settings' => ['missing settings', true, false, true, [], false],
            'hash save fails after Slack success' => ['save fails', false, false, true, ['success', 'error'], false],
            'hash save and error post fail' => [
                'save and error post fail', false, false, true, ['success', 'error'], false,
            ],
        ];
    }

    #[DataProvider('outcomes')]
    public function testHistoryAndExecutionLog(
        string $scenario,
        bool $shouldCheck,
        bool $isSuccessful,
        bool $hasAcquiredCsv,
        array $notificationTypes,
        bool $shouldAdvanceHash,
    ): void {
        $originalHash = match ($scenario) {
            'unchanged' => hash('sha256', self::NEW_DETAIL),
            'unmatched' => str_repeat('0', 64),
            default => hash('sha256', self::OLD_DETAIL),
        };
        $repository = new EtcNotificationRepository($this->connection);
        $repository->recordHash(str_repeat('a', 64), '2023-01-01 01:00:00', str_repeat('1', 40));
        $repository->recordHash($originalHash, '2024-01-01 02:00:00', str_repeat('2', 40));

        $this->connection->exec(
            'INSERT INTO etc_execution_log (started_at, is_check, exit_code) '
            . 'VALUES (UTC_TIMESTAMP(6) - INTERVAL 91 DAY, 0, 0), (UTC_TIMESTAMP(6) - INTERVAL 89 DAY, 0, 0)',
        );

        $settings = self::SETTINGS;
        if ($scenario === 'missing settings') {
            $settings['ETC_SLACK_ERROR_CHANNEL_ID'] = '';
        }
        $csv = $scenario === 'invalid CSV' ? 'private unexpected contents' : self::HEADER . self::ROWS;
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
            new Response(200, ['Content-Type' => 'text/csv'], mb_convert_encoding($csv, 'SJIS', 'UTF-8')),
        ]));
        $etcRequests = [];
        $etcTransport->push(Middleware::history($etcRequests));
        $slackReply = match ($scenario) {
            'rejection' => '{"ok":false,"error":"private Slack error"}',
            'invalid Slack reply' => '{"ok":true}',
            default => '{"ok":true,"ts":"1234567890.123456"}',
        };
        $slackResponses = [new Response(200, [], $slackReply)];
        $shouldFailHashSave = in_array($scenario, ['save fails', 'save and error post fail'], true);
        if ($shouldFailHashSave) {
            $slackResponses[] = new Response(
                200,
                [],
                $scenario === 'save and error post fail' ? '{"ok":false}' : $slackReply,
            );
        }
        $slackTransport = HandlerStack::create(new MockHandler($slackResponses));
        $slackRequests = [];
        $slackTransport->push(Middleware::history($slackRequests));
        $service = new EtcNotificationService(
            $this->connectionFactory,
            new EtcCsvClient(new Client(['handler' => $etcTransport])),
            new SlackClient(new Client(['handler' => $slackTransport]), 'example-token'),
            $settings,
        );

        if ($shouldFailHashSave) {
            $this->connection->exec(
                "CREATE TRIGGER example_etc_fail_hash_save BEFORE INSERT ON etc_notification_history "
                    . "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'private write failure'",
            );
        }
        try {
            $result = $service->run($shouldCheck);
        } finally {
            if ($shouldFailHashSave) {
                $this->connection->exec('DROP TRIGGER example_etc_fail_hash_save');
            }
        }

        self::assertSame($isSuccessful, $result['success']);
        if ($shouldFailHashSave) {
            self::assertSame('Slack通知後に利用明細ハッシュを保存できませんでした。', $result['failure_reason']);
        }
        self::assertSame(
            $scenario === 'save and error post fail' ? 'Slackエラー通知の成功を確認できませんでした。' : null,
            $result['notification_error'],
        );
        self::assertSame(
            $shouldAdvanceHash ? hash('sha256', self::NEW_DETAIL) : $originalHash,
            $repository->findLatestHash(),
        );
        self::assertSame(
            $shouldAdvanceHash ? 1 : 0,
            $this->connection->query(
                'SELECT COUNT(notified_at) FROM etc_notification_history WHERE source_commit IS NULL',
            )->fetchColumn(),
        );
        self::assertSame(
            $shouldAdvanceHash ? 3 : 2,
            $this->connection->query('SELECT COUNT(*) FROM etc_notification_history')->fetchColumn(),
        );
        self::assertCount(4, $etcRequests);
        self::assertSame('session=example', $etcRequests[1]['request']->getHeaderLine('Cookie'));
        self::assertStringContainsString(
            'risPassword=example-password',
            (string) $etcRequests[1]['request']->getBody(),
        );
        self::assertSame('GET', $etcRequests[2]['request']->getMethod());
        self::assertSame('', (string) $etcRequests[2]['request']->getBody());
        self::assertSame(75.0, $etcRequests[0]['options']['timeout']);

        self::assertCount(count($notificationTypes), $slackRequests);
        foreach ($notificationTypes as $index => $notificationType) {
            $isError = $notificationType === 'error';
            $request = $slackRequests[$index]['request'];
            self::assertSame('https://slack.com/api/chat.postMessage', (string) $request->getUri());
            self::assertSame([
                'channel' => $isError ? 'C0000000002' : 'C0000000001',
                'text' => $isError
                    ? "エラーのサンプル\n\n" . $result['failure_reason']
                    : "明細のサンプル\n\n" . self::NEW_DETAIL . "\n\n" . self::MIDDLE_DETAIL,
                'username' => 'Example ETC',
                'icon_url' => $isError ? 'https://example.test/error.png' : 'https://example.test/notification.png',
            ], json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR));
        }

        $statement = $this->connection->prepare('SELECT * FROM etc_execution_log WHERE id > :id ORDER BY id');
        $statement->execute(['id' => $this->lastExistingExecutionId]);
        $logs = $statement->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(2, $logs);
        self::assertNull($logs[0]['elapsed_milliseconds']);
        $log = $logs[1];
        self::assertSame((int) $shouldCheck, $log['is_check']);
        self::assertSame((int) $hasAcquiredCsv, $log['is_csv_acquired']);
        self::assertSame($isSuccessful ? 0 : 1, $log['exit_code']);
        self::assertSame($result['failure_reason'], $log['failure_reason']);
        self::assertSame($result['notification_error'], $log['notification_error']);
        self::assertIsInt($log['elapsed_milliseconds']);
        self::assertStringNotContainsString('private', (string) $log['failure_reason']);
    }

    public function testConcurrentExecutionStopsBeforeCommunication(): void
    {
        $repository = new EtcNotificationRepository($this->connection);
        self::assertTrue($repository->lockNotificationHistory());

        $transport = new MockHandler([new Response(200)]);
        $client = new Client(['handler' => HandlerStack::create($transport)]);
        $service = new EtcNotificationService(
            $this->connectionFactory,
            new EtcCsvClient($client),
            new SlackClient($client, 'example-token'),
            self::SETTINGS,
        );

        self::assertFalse($service->run()['success']);
        self::assertCount(1, $transport);
    }
}
