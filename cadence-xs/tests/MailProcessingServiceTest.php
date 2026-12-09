<?php

declare(strict_types=1);

namespace Bvlion\CadenceXs\Tests;

use Bvlion\CadenceXs\Mail\HtmlToPdfConverter;
use Bvlion\CadenceXs\Mail\ImapMailbox;
use Bvlion\CadenceXs\Mail\MailProcessingHistoryRepository;
use Bvlion\CadenceXs\Mail\MailProcessingService;
use Bvlion\CadenceXs\Mail\MailRuleRepository;
use Bvlion\CadenceXs\Mail\MimeMessageDecoder;
use Bvlion\CadenceXs\Slack\SlackClient;
use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MailProcessingServiceTest extends TestCase
{
    private function exampleReceivedAt(): DateTimeImmutable
    {
        return new DateTimeImmutable(
            '2026-03-05 07:09:02',
            new DateTimeZone('Asia/Tokyo'),
        );
    }

    public function testSuccessfulMessageIsPostedSeenMovedAndCompleted(): void
    {
        $mailRuleRepository = $this->createStub(MailRuleRepository::class);
        $mailRuleRepository->method('findEnabledRules')->willReturn([
            [
                'target_from' => 'EXAMPLE-SENDER',
                'to_folder' => 'ExampleArchive',
                'channel_id' => 'C0000000000',
                'user_name' => 'Example Forwarder',
                'icon_url' => 'https://example.test/icon.png',
                'prefix_format' => '',
            ],
        ]);
        $mailbox = $this->createMock(ImapMailbox::class);
        $mailbox
            ->expects(self::once())
            ->method('connect')
            ->with(false, false);
        $mailbox
            ->expects(self::once())
            ->method('getUidValidity')
            ->willReturn(123456);
        $mailbox
            ->expects(self::once())
            ->method('searchMessages')
            ->willReturn([
                [
                    'uid' => 101,
                    'sender' => 'example-sender@example.test',
                    'subject' => 'Example received message.',
                ],
            ]);
        $mailbox
            ->expects(self::once())
            ->method('readMessage')
            ->with(101, self::isInstanceOf(MimeMessageDecoder::class))
            ->willReturn([
                'subject' => 'Example subject.',
                'body' => 'Example body.',
                'html_body' => '',
                'received_at' => $this->exampleReceivedAt(),
            ]);
        $mailbox
            ->expects(self::once())
            ->method('markMessageAsSeen')
            ->with(101);
        $mailbox
            ->expects(self::once())
            ->method('moveMessage')
            ->with(101, 'ExampleArchive');
        $mailbox->expects(self::once())->method('disconnect');
        $historyRepository = $this->createMock(
            MailProcessingHistoryRepository::class,
        );
        $historyRepository
            ->expects(self::once())
            ->method('find')
            ->with('example-mailbox', 123456, 101)
            ->willReturn(null);
        $historyRepository
            ->expects(self::once())
            ->method('recordSlackPosted')
            ->with(
                'example-mailbox',
                123456,
                101,
                '1234567890.123456',
            );
        $historyRepository
            ->expects(self::once())
            ->method('markCompleted')
            ->with('example-mailbox', 123456, 101);
        $requestHistory = [];
        $mockHandler = new MockHandler([
            new Response(
                200,
                [],
                '{"ok":true,"ts":"1234567890.123456"}',
            ),
        ]);
        $handlerStack = HandlerStack::create($mockHandler);
        $handlerStack->push(Middleware::history($requestHistory));
        $service = new MailProcessingService(
            $mailRuleRepository,
            $mailbox,
            new MimeMessageDecoder(),
            new HtmlToPdfConverter(),
            $historyRepository,
            new SlackClient(
                new Client(['handler' => $handlerStack]),
                'xoxb-example-bot-token',
            ),
            'example-mailbox',
        );

        $result = $service->process();

        self::assertSame(
            ['success' => true, 'failure_count' => 0, 'failure_details' => []],
            $result,
        );
        self::assertCount(1, $requestHistory);
        self::assertSame(
            [
                'channel' => 'C0000000000',
                'text' => "件名：Example subject.\n"
                    . "----------\nExample body.\n----------",
                'username' => 'Example Forwarder',
                'icon_url' => 'https://example.test/icon.png',
            ],
            json_decode(
                (string) $requestHistory[0]['request']->getBody(),
                true,
                flags: JSON_THROW_ON_ERROR,
            ),
        );
    }

    public function testDisplayNameIncludesFormattedReceivedDate(): void
    {
        $mailRuleRepository = $this->createStub(MailRuleRepository::class);
        $mailRuleRepository->method('findEnabledRules')->willReturn([
            [
                'target_from' => 'example-sender',
                'to_folder' => 'ExampleArchive',
                'channel_id' => 'C0000000000',
                'user_name' => 'Example Forwarder',
                'icon_url' => 'https://example.test/icon.png',
                'prefix_format' => "'受信 'yyyy/MM/dd HH:mm",
            ],
        ]);
        $mailbox = $this->createMock(ImapMailbox::class);
        $mailbox->expects(self::once())->method('connect');
        $mailbox->method('getUidValidity')->willReturn(123456);
        $mailbox->method('searchMessages')->willReturn([
            [
                'uid' => 101,
                'sender' => 'example-sender@example.test',
                'subject' => 'Example received message.',
            ],
        ]);
        $mailbox->method('readMessage')->willReturn([
            'subject' => 'Example subject.',
            'body' => 'Example body.',
            'html_body' => '',
            'received_at' => $this->exampleReceivedAt(),
        ]);
        $mailbox->method('markMessageAsSeen');
        $mailbox->method('moveMessage');
        $mailbox->expects(self::once())->method('disconnect');
        $historyRepository = $this->createStub(
            MailProcessingHistoryRepository::class,
        );
        $historyRepository->method('find')->willReturn(null);
        $requestHistory = [];
        $mockHandler = new MockHandler([
            new Response(
                200,
                [],
                '{"ok":true,"ts":"1234567890.123456"}',
            ),
        ]);
        $handlerStack = HandlerStack::create($mockHandler);
        $handlerStack->push(Middleware::history($requestHistory));
        $service = new MailProcessingService(
            $mailRuleRepository,
            $mailbox,
            new MimeMessageDecoder(),
            new HtmlToPdfConverter(),
            $historyRepository,
            new SlackClient(
                new Client(['handler' => $handlerStack]),
                'xoxb-example-bot-token',
            ),
            'example-mailbox',
        );

        $result = $service->process();

        self::assertSame(
            ['success' => true, 'failure_count' => 0, 'failure_details' => []],
            $result,
        );
        $payload = json_decode(
            (string) $requestHistory[0]['request']->getBody(),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertSame(
            'Example Forwarder受信 2026/03/05 07:09',
            $payload['username'],
        );
    }

    public function testMissingReceivedDateWithNonEmptyPrefixFormatFallsBackToPlainUserName(): void
    {
        $mailRuleRepository = $this->createStub(MailRuleRepository::class);
        $mailRuleRepository->method('findEnabledRules')->willReturn([
            [
                'target_from' => 'example-sender',
                'to_folder' => 'ExampleArchive',
                'channel_id' => 'C0000000000',
                'user_name' => 'Example Forwarder',
                'icon_url' => 'https://example.test/icon.png',
                'prefix_format' => 'yyyy/MM/dd HH:mm',
            ],
        ]);
        $mailbox = $this->createMock(ImapMailbox::class);
        $mailbox->expects(self::once())->method('connect');
        $mailbox->method('getUidValidity')->willReturn(123456);
        $mailbox->method('searchMessages')->willReturn([
            [
                'uid' => 101,
                'sender' => 'example-sender@example.test',
                'subject' => 'Example received message.',
            ],
        ]);
        $mailbox->method('readMessage')->willReturn([
            'subject' => 'Example subject.',
            'body' => 'Example body.',
            'html_body' => '',
            'received_at' => null,
        ]);
        $mailbox
            ->expects(self::once())
            ->method('markMessageAsSeen')
            ->with(101);
        $mailbox
            ->expects(self::once())
            ->method('moveMessage')
            ->with(101, 'ExampleArchive');
        $mailbox->expects(self::once())->method('disconnect');
        $historyRepository = $this->createMock(
            MailProcessingHistoryRepository::class,
        );
        $historyRepository->method('find')->willReturn(null);
        $historyRepository
            ->expects(self::once())
            ->method('recordSlackPosted')
            ->with(
                'example-mailbox',
                123456,
                101,
                '1234567890.123456',
            );
        $historyRepository
            ->expects(self::once())
            ->method('markCompleted')
            ->with('example-mailbox', 123456, 101);
        $requestHistory = [];
        $mockHandler = new MockHandler([
            new Response(
                200,
                [],
                '{"ok":true,"ts":"1234567890.123456"}',
            ),
        ]);
        $handlerStack = HandlerStack::create($mockHandler);
        $handlerStack->push(Middleware::history($requestHistory));
        $service = new MailProcessingService(
            $mailRuleRepository,
            $mailbox,
            new MimeMessageDecoder(),
            new HtmlToPdfConverter(),
            $historyRepository,
            new SlackClient(
                new Client(['handler' => $handlerStack]),
                'xoxb-example-bot-token',
            ),
            'example-mailbox',
        );

        $result = $service->process();

        self::assertSame(
            ['success' => true, 'failure_count' => 0, 'failure_details' => []],
            $result,
        );
        $payload = json_decode(
            (string) $requestHistory[0]['request']->getBody(),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertSame('Example Forwarder', $payload['username']);
    }

    public function testMissingSlackDisplayDataFailsMessage(): void
    {
        $mailRuleRepository = $this->createStub(MailRuleRepository::class);
        $mailRuleRepository->method('findEnabledRules')->willReturn([
            [
                'target_from' => 'example-sender',
                'to_folder' => 'ExampleArchive',
                'channel_id' => 'C0000000000',
                'user_name' => null,
                'icon_url' => null,
                'prefix_format' => null,
            ],
        ]);
        $mailbox = $this->createMock(ImapMailbox::class);
        $mailbox->expects(self::once())->method('connect');
        $mailbox->method('getUidValidity')->willReturn(123456);
        $mailbox->method('searchMessages')->willReturn([
            [
                'uid' => 101,
                'sender' => 'example-sender@example.test',
                'subject' => 'Example received message.',
            ],
        ]);
        $mailbox->method('readMessage')->willReturn([
            'subject' => 'Example subject.',
            'body' => 'Example body.',
            'html_body' => '',
            'received_at' => $this->exampleReceivedAt(),
        ]);
        $mailbox->expects(self::never())->method('markMessageAsSeen');
        $mailbox->expects(self::never())->method('moveMessage');
        $mailbox->expects(self::once())->method('disconnect');
        $historyRepository = $this->createMock(
            MailProcessingHistoryRepository::class,
        );
        $historyRepository->method('find')->willReturn(null);
        $historyRepository
            ->expects(self::never())
            ->method('recordSlackPosted');
        $historyRepository->expects(self::never())->method('markCompleted');
        $requestHistory = [];
        $handlerStack = HandlerStack::create(new MockHandler());
        $handlerStack->push(Middleware::history($requestHistory));
        $service = new MailProcessingService(
            $mailRuleRepository,
            $mailbox,
            new MimeMessageDecoder(),
            new HtmlToPdfConverter(),
            $historyRepository,
            new SlackClient(
                new Client(['handler' => $handlerStack]),
                'xoxb-example-bot-token',
            ),
            'example-mailbox',
        );

        self::assertSame(
            [
                'success' => false,
                'failure_count' => 1,
                'failure_details' => [
                    ['stage' => 'slack_display_data', 'reason' => 'display_data_missing', 'count' => 1],
                ],
            ],
            $service->process(),
        );
        self::assertCount(0, $requestHistory);
    }

    public function testNoEnabledRuleDoesNotConnectOrPost(): void
    {
        $mailRuleRepository = $this->createStub(MailRuleRepository::class);
        $mailRuleRepository->method('findEnabledRules')->willReturn([]);
        $mailbox = $this->createMock(ImapMailbox::class);
        $mailbox->expects(self::never())->method('connect');
        $historyRepository = $this->createStub(
            MailProcessingHistoryRepository::class,
        );
        $requestHistory = [];
        $handlerStack = HandlerStack::create(new MockHandler());
        $handlerStack->push(Middleware::history($requestHistory));
        $service = new MailProcessingService(
            $mailRuleRepository,
            $mailbox,
            new MimeMessageDecoder(),
            new HtmlToPdfConverter(),
            $historyRepository,
            new SlackClient(
                new Client(['handler' => $handlerStack]),
                'xoxb-example-bot-token',
            ),
            'example-mailbox',
        );

        self::assertSame(
            ['success' => true, 'failure_count' => 0, 'failure_details' => []],
            $service->process(),
        );
        self::assertCount(0, $requestHistory);
    }

    public function testNoTargetMessageReturnsSuccessWithoutPosting(): void
    {
        $mailRuleRepository = $this->createStub(MailRuleRepository::class);
        $mailRuleRepository->method('findEnabledRules')->willReturn([
            [
                'target_from' => 'example-sender',
                'to_folder' => 'ExampleArchive',
                'channel_id' => 'C0000000000',
                'user_name' => 'Example Forwarder',
                'icon_url' => 'https://example.test/icon.png',
                'prefix_format' => '',
            ],
        ]);
        $mailbox = $this->createMock(ImapMailbox::class);
        $mailbox->expects(self::once())->method('connect');
        $mailbox->method('getUidValidity')->willReturn(123456);
        $mailbox->method('searchMessages')->willReturn([]);
        $mailbox->expects(self::never())->method('readMessage');
        $mailbox->expects(self::never())->method('markMessageAsSeen');
        $mailbox->expects(self::never())->method('moveMessage');
        $mailbox->expects(self::once())->method('disconnect');
        $historyRepository = $this->createStub(
            MailProcessingHistoryRepository::class,
        );
        $requestHistory = [];
        $handlerStack = HandlerStack::create(new MockHandler());
        $handlerStack->push(Middleware::history($requestHistory));
        $service = new MailProcessingService(
            $mailRuleRepository,
            $mailbox,
            new MimeMessageDecoder(),
            new HtmlToPdfConverter(),
            $historyRepository,
            new SlackClient(
                new Client(['handler' => $handlerStack]),
                'xoxb-example-bot-token',
            ),
            'example-mailbox',
        );

        self::assertSame(
            ['success' => true, 'failure_count' => 0, 'failure_details' => []],
            $service->process(),
        );
        self::assertCount(0, $requestHistory);
    }

    public function testMailSearchFailureLogsOnlyStageAndRethrows(): void
    {
        $mailRuleRepository = $this->createStub(MailRuleRepository::class);
        $mailRuleRepository->method('findEnabledRules')->willReturn([
            [
                'target_from' => 'example-sender',
                'to_folder' => 'ExampleArchive',
                'channel_id' => null,
                'user_name' => null,
                'icon_url' => null,
                'prefix_format' => null,
            ],
        ]);
        $failure = new RuntimeException('Example private IMAP response.');
        $mailbox = $this->createMock(ImapMailbox::class);
        $mailbox->method('searchMessages')->willThrowException($failure);
        $mailbox->expects(self::once())->method('disconnect');
        $service = new MailProcessingService(
            $mailRuleRepository,
            $mailbox,
            new MimeMessageDecoder(),
            new HtmlToPdfConverter(),
            $this->createStub(MailProcessingHistoryRepository::class),
            new SlackClient(new Client(['handler' => new MockHandler()]), 'example-token'),
            'example-mailbox',
        );
        $logPath = tempnam(sys_get_temp_dir(), 'cadence-xs-test-');
        self::assertNotFalse($logPath);
        $previousErrorLog = ini_set('error_log', $logPath);

        try {
            $service->process();
            self::fail('メール一覧の取得が失敗しませんでした。');
        } catch (RuntimeException $exception) {
            self::assertSame($failure, $exception);
            $log = file_get_contents($logPath);
            self::assertIsString($log);
            self::assertStringContainsString('cadence-xs mail processing failed at mail_search', $log);
            self::assertStringNotContainsString($failure->getMessage(), $log);
        } finally {
            ini_set('error_log', (string) $previousErrorLog);
            unlink($logPath);
        }
    }

    public function testSlackFailureDoesNotMoveMessage(): void
    {
        $mailRuleRepository = $this->createStub(MailRuleRepository::class);
        $mailRuleRepository->method('findEnabledRules')->willReturn([
            [
                'target_from' => 'example-sender',
                'to_folder' => 'ExampleArchive',
                'channel_id' => 'C0000000000',
                'user_name' => 'Example Forwarder',
                'icon_url' => 'https://example.test/icon.png',
                'prefix_format' => '',
            ],
        ]);
        $mailbox = $this->createMock(ImapMailbox::class);
        $mailbox->expects(self::once())->method('connect');
        $mailbox->method('getUidValidity')->willReturn(123456);
        $mailbox->method('searchMessages')->willReturn([
            [
                'uid' => 101,
                'sender' => 'example-sender@example.test',
                'subject' => 'Example received message.',
            ],
        ]);
        $mailbox->method('readMessage')->willReturn([
            'subject' => 'Example subject.',
            'body' => 'Example body.',
            'html_body' => '',
            'received_at' => $this->exampleReceivedAt(),
        ]);
        $mailbox->expects(self::never())->method('markMessageAsSeen');
        $mailbox->expects(self::never())->method('moveMessage');
        $mailbox->expects(self::once())->method('disconnect');
        $historyRepository = $this->createMock(
            MailProcessingHistoryRepository::class,
        );
        $historyRepository->method('find')->willReturn(null);
        $historyRepository
            ->expects(self::never())
            ->method('recordSlackPosted');
        $historyRepository->expects(self::never())->method('markCompleted');
        $service = new MailProcessingService(
            $mailRuleRepository,
            $mailbox,
            new MimeMessageDecoder(),
            new HtmlToPdfConverter(),
            $historyRepository,
            new SlackClient(
                new Client([
                    'handler' => new MockHandler([
                        new Response(
                            200,
                            [],
                            '{"ok":false,"error":"channel_not_found"}',
                        ),
                    ]),
                ]),
                'xoxb-example-bot-token',
            ),
            'example-mailbox',
        );

        self::assertSame(
            [
                'success' => false,
                'failure_count' => 1,
                'failure_details' => [
                    ['stage' => 'slack_post', 'reason' => 'channel_not_found', 'count' => 1],
                ],
            ],
            $service->process(),
        );
    }

    public function testDifferentFailuresAreCountedSafelyAndProcessingContinues(): void
    {
        $mailRuleRepository = $this->createStub(MailRuleRepository::class);
        $mailRuleRepository->method('findEnabledRules')->willReturn([
            [
                'target_from' => 'example-sender',
                'to_folder' => 'ExampleArchive',
                'channel_id' => 'C0000000000',
                'user_name' => 'Example Forwarder',
                'icon_url' => 'https://example.test/icon.png',
                'prefix_format' => '',
            ],
        ]);
        $mailbox = $this->createMock(ImapMailbox::class);
        $mailbox->expects(self::once())->method('connect');
        $mailbox->method('getUidValidity')->willReturn(123456);
        $mailbox->method('searchMessages')->willReturn(array_map(
            static fn (int $uid): array => [
                'uid' => $uid,
                'sender' => 'example-sender@example.test',
                'subject' => 'Example private subject.',
            ],
            range(101, 108),
        ));
        $mailbox
            ->expects(self::exactly(7))
            ->method('readMessage')
            ->willReturnCallback(
                function (
                    int $uid,
                    MimeMessageDecoder $decoder,
                ): array {
                    self::assertInstanceOf(
                        MimeMessageDecoder::class,
                        $decoder,
                    );

                    if ($uid === 101 || $uid === 102) {
                        throw new RuntimeException(
                            'IMAP message body fetch failed.',
                        );
                    }

                    return [
                        'subject' => 'Example private subject.',
                        'body' => 'Example private body.',
                        'html_body' => '',
                        'received_at' => $this->exampleReceivedAt(),
                    ];
                },
            );
        $seenUids = [];
        $mailbox->expects(self::exactly(2))->method('markMessageAsSeen')->willReturnCallback(
            static function (int $uid) use (&$seenUids): void {
                $seenUids[] = $uid;
            },
        );
        $movedUids = [];
        $mailbox
            ->expects(self::exactly(2))
            ->method('moveMessage')
            ->with(self::anything(), 'ExampleArchive')
            ->willReturnCallback(static function (int $uid) use (&$movedUids): void {
                $movedUids[] = $uid;
            });
        $mailbox->expects(self::once())->method('disconnect');
        $historyRepository = $this->createMock(
            MailProcessingHistoryRepository::class,
        );
        $historyRepository
            ->expects(self::exactly(8))
            ->method('find')
            ->willReturnCallback(static function (string $mailboxIdentifier, int $uidValidity, int $uid): ?array {
                if ($uid === 105) {
                    throw new PDOException('Example private database read error.');
                }

                return null;
            });
        $historyRepository
            ->expects(self::exactly(3))
            ->method('recordSlackPosted')
            ->with(
                'example-mailbox',
                123456,
                self::anything(),
                '1234567890.123456',
            )
            ->willReturnCallback(static function (string $mailboxIdentifier, int $uidValidity, int $uid): void {
                if ($uid === 106) {
                    throw new PDOException('Example private database write error.');
                }
            });
        $completedUids = [];
        $historyRepository
            ->expects(self::exactly(2))
            ->method('markCompleted')
            ->with('example-mailbox', 123456, self::anything())
            ->willReturnCallback(static function (
                string $mailboxIdentifier,
                int $uidValidity,
                int $uid,
            ) use (&$completedUids): void {
                if ($uid === 107) {
                    throw new PDOException('Example private completion error.');
                }

                $completedUids[] = $uid;
            });
        $requestHistory = [];
        $mockHandler = new MockHandler([
            new Response(
                200,
                [],
                '{"ok":false,"error":"channel_not_found","detail":"C0000000000"}',
            ),
            new Response(200, [], '{"ok":false,"error":"example_private_token"}'),
            new Response(200, [], '{"ok":true,"ts":"1234567890.123456"}'),
            new Response(200, [], '{"ok":true,"ts":"1234567890.123456"}'),
            new Response(200, [], '{"ok":true,"ts":"1234567890.123456"}'),
        ]);
        $handlerStack = HandlerStack::create($mockHandler);
        $handlerStack->push(Middleware::history($requestHistory));
        $service = new MailProcessingService(
            $mailRuleRepository,
            $mailbox,
            new MimeMessageDecoder(),
            new HtmlToPdfConverter(),
            $historyRepository,
            new SlackClient(
                new Client(['handler' => $handlerStack]),
                'xoxb-example-bot-token',
            ),
            'example-mailbox',
        );

        $result = $service->process();

        self::assertSame([
            'success' => false,
            'failure_count' => 7,
            'failure_details' => [
                ['stage' => 'mail_read', 'reason' => 'body_fetch_failed', 'count' => 2],
                ['stage' => 'slack_post', 'reason' => 'channel_not_found', 'count' => 1],
                ['stage' => 'slack_post', 'reason' => 'api_request_failed', 'count' => 1],
                ['stage' => 'history_read', 'reason' => 'database_query_failed', 'count' => 1],
                ['stage' => 'history_record_slack_post', 'reason' => 'database_query_failed', 'count' => 1],
                ['stage' => 'history_mark_completed', 'reason' => 'database_query_failed', 'count' => 1],
            ],
        ], $result);
        self::assertSame($result['failure_count'], array_sum(array_column($result['failure_details'], 'count')));
        self::assertSame([107, 108], $seenUids);
        self::assertSame([107, 108], $movedUids);
        self::assertSame([108], $completedUids);
        self::assertCount(5, $requestHistory);
    }

    public function testSeenFailureKeepsSlackPostedHistoryIncomplete(): void
    {
        $mailRuleRepository = $this->createStub(MailRuleRepository::class);
        $mailRuleRepository->method('findEnabledRules')->willReturn([
            [
                'target_from' => 'example-sender',
                'to_folder' => 'ExampleArchive',
                'channel_id' => 'C0000000000',
                'user_name' => 'Example Forwarder',
                'icon_url' => 'https://example.test/icon.png',
                'prefix_format' => '',
            ],
        ]);
        $mailbox = $this->createMock(ImapMailbox::class);
        $mailbox->expects(self::once())->method('connect');
        $mailbox->method('getUidValidity')->willReturn(123456);
        $mailbox->method('searchMessages')->willReturn([
            [
                'uid' => 101,
                'sender' => 'example-sender@example.test',
                'subject' => 'Example received message.',
            ],
        ]);
        $mailbox->method('readMessage')->willReturn([
            'subject' => 'Example subject.',
            'body' => 'Example body.',
            'html_body' => '',
            'received_at' => $this->exampleReceivedAt(),
        ]);
        $mailbox
            ->expects(self::once())
            ->method('markMessageAsSeen')
            ->with(101)
            ->willThrowException(
                new RuntimeException('IMAP message update failed.'),
            );
        $mailbox->expects(self::never())->method('moveMessage');
        $mailbox->expects(self::once())->method('disconnect');
        $historyRepository = $this->createMock(
            MailProcessingHistoryRepository::class,
        );
        $historyRepository->method('find')->willReturn(null);
        $historyRepository
            ->expects(self::once())
            ->method('recordSlackPosted')
            ->with(
                'example-mailbox',
                123456,
                101,
                '1234567890.123456',
            );
        $historyRepository->expects(self::never())->method('markCompleted');
        $requestHistory = [];
        $mockHandler = new MockHandler([
            new Response(
                200,
                [],
                '{"ok":true,"ts":"1234567890.123456"}',
            ),
        ]);
        $handlerStack = HandlerStack::create($mockHandler);
        $handlerStack->push(Middleware::history($requestHistory));
        $service = new MailProcessingService(
            $mailRuleRepository,
            $mailbox,
            new MimeMessageDecoder(),
            new HtmlToPdfConverter(),
            $historyRepository,
            new SlackClient(
                new Client(['handler' => $handlerStack]),
                'xoxb-example-bot-token',
            ),
            'example-mailbox',
        );

        self::assertSame(
            [
                'success' => false,
                'failure_count' => 1,
                'failure_details' => [
                    ['stage' => 'mail_mark_seen', 'reason' => 'operation_failed', 'count' => 1],
                ],
            ],
            $service->process(),
        );
        self::assertCount(1, $requestHistory);
    }

    public function testExpungeFailureKeepsSlackPostedHistoryIncomplete(): void
    {
        $mailRuleRepository = $this->createStub(MailRuleRepository::class);
        $mailRuleRepository->method('findEnabledRules')->willReturn([
            [
                'target_from' => 'example-sender',
                'to_folder' => 'ExampleArchive',
                'channel_id' => 'C0000000000',
                'user_name' => 'Example Forwarder',
                'icon_url' => 'https://example.test/icon.png',
                'prefix_format' => '',
            ],
        ]);
        $mailbox = $this->createMock(ImapMailbox::class);
        $mailbox->expects(self::once())->method('connect');
        $mailbox->method('getUidValidity')->willReturn(123456);
        $mailbox->method('searchMessages')->willReturn([
            [
                'uid' => 101,
                'sender' => 'example-sender@example.test',
                'subject' => 'Example received message.',
            ],
        ]);
        $mailbox->method('readMessage')->willReturn([
            'subject' => 'Example subject.',
            'body' => 'Example body.',
            'html_body' => '',
            'received_at' => $this->exampleReceivedAt(),
        ]);
        $mailbox->expects(self::once())->method('markMessageAsSeen');
        $mailbox
            ->expects(self::once())
            ->method('moveMessage')
            ->willThrowException(
                new RuntimeException('IMAP message move failed.'),
            );
        $mailbox->expects(self::once())->method('disconnect');
        $historyRepository = $this->createMock(
            MailProcessingHistoryRepository::class,
        );
        $historyRepository->method('find')->willReturn(null);
        $historyRepository
            ->expects(self::once())
            ->method('recordSlackPosted');
        $historyRepository->expects(self::never())->method('markCompleted');
        $service = new MailProcessingService(
            $mailRuleRepository,
            $mailbox,
            new MimeMessageDecoder(),
            new HtmlToPdfConverter(),
            $historyRepository,
            new SlackClient(
                new Client([
                    'handler' => new MockHandler([
                        new Response(
                            200,
                            [],
                            '{"ok":true,"ts":"1234567890.123456"}',
                        ),
                    ]),
                ]),
                'xoxb-example-bot-token',
            ),
            'example-mailbox',
        );

        self::assertSame(
            [
                'success' => false,
                'failure_count' => 1,
                'failure_details' => [
                    ['stage' => 'mail_move', 'reason' => 'operation_failed', 'count' => 1],
                ],
            ],
            $service->process(),
        );
    }

    public function testRetryAfterMoveFailureDoesNotPostAgain(): void
    {
        $mailRuleRepository = $this->createStub(MailRuleRepository::class);
        $mailRuleRepository->method('findEnabledRules')->willReturn([
            [
                'target_from' => 'example-sender',
                'to_folder' => 'ExampleArchive',
                'channel_id' => 'C0000000000',
                'user_name' => 'Example Forwarder',
                'icon_url' => 'https://example.test/icon.png',
                'prefix_format' => '',
            ],
        ]);
        $mailbox = $this->createMock(ImapMailbox::class);
        $mailbox->expects(self::once())->method('connect');
        $mailbox->method('getUidValidity')->willReturn(123456);
        $mailbox->method('searchMessages')->willReturn([
            [
                'uid' => 101,
                'sender' => 'example-sender@example.test',
                'subject' => 'Example received message.',
            ],
        ]);
        $mailbox->expects(self::never())->method('readMessage');
        $mailbox
            ->expects(self::once())
            ->method('markMessageAsSeen')
            ->with(101);
        $mailbox
            ->expects(self::once())
            ->method('moveMessage')
            ->with(101, 'ExampleArchive');
        $mailbox->expects(self::once())->method('disconnect');
        $historyRepository = $this->createMock(
            MailProcessingHistoryRepository::class,
        );
        $historyRepository->method('find')->willReturn([
            'slack_posted' => true,
            'completed' => false,
            'slack_timestamp' => '1234567890.123456',
        ]);
        $historyRepository
            ->expects(self::never())
            ->method('recordSlackPosted');
        $historyRepository
            ->expects(self::once())
            ->method('markCompleted')
            ->with('example-mailbox', 123456, 101);
        $requestHistory = [];
        $handlerStack = HandlerStack::create(new MockHandler());
        $handlerStack->push(Middleware::history($requestHistory));
        $service = new MailProcessingService(
            $mailRuleRepository,
            $mailbox,
            new MimeMessageDecoder(),
            new HtmlToPdfConverter(),
            $historyRepository,
            new SlackClient(
                new Client(['handler' => $handlerStack]),
                'xoxb-example-bot-token',
            ),
            'example-mailbox',
        );

        self::assertSame(
            ['success' => true, 'failure_count' => 0, 'failure_details' => []],
            $service->process(),
        );
        self::assertCount(0, $requestHistory);
    }

    public function testNullChannelIdSkipsSlackPostButMarksSeenMovedAndCompleted(): void
    {
        $mailRuleRepository = $this->createStub(MailRuleRepository::class);
        $mailRuleRepository->method('findEnabledRules')->willReturn([
            [
                'target_from' => 'example-sender',
                'to_folder' => 'ExampleArchive',
                'channel_id' => null,
                'user_name' => null,
                'icon_url' => null,
                'prefix_format' => null,
            ],
        ]);
        $mailbox = $this->createMock(ImapMailbox::class);
        $mailbox
            ->expects(self::once())
            ->method('connect')
            ->with(false, false);
        $mailbox
            ->expects(self::once())
            ->method('getUidValidity')
            ->willReturn(123456);
        $mailbox
            ->expects(self::once())
            ->method('searchMessages')
            ->willReturn([
                [
                    'uid' => 101,
                    'sender' => 'example-sender@example.test',
                    'subject' => 'Example received message.',
                ],
            ]);
        $mailbox->expects(self::never())->method('readMessage');
        $mailbox
            ->expects(self::once())
            ->method('markMessageAsSeen')
            ->with(101);
        $mailbox
            ->expects(self::once())
            ->method('moveMessage')
            ->with(101, 'ExampleArchive');
        $mailbox->expects(self::once())->method('disconnect');
        $historyRepository = $this->createMock(
            MailProcessingHistoryRepository::class,
        );
        $historyRepository
            ->expects(self::once())
            ->method('find')
            ->with('example-mailbox', 123456, 101)
            ->willReturn(null);
        $historyRepository
            ->expects(self::never())
            ->method('recordSlackPosted');
        $historyRepository
            ->expects(self::once())
            ->method('markCompleted')
            ->with('example-mailbox', 123456, 101);
        $requestHistory = [];
        $handlerStack = HandlerStack::create(new MockHandler());
        $handlerStack->push(Middleware::history($requestHistory));
        $service = new MailProcessingService(
            $mailRuleRepository,
            $mailbox,
            new MimeMessageDecoder(),
            new HtmlToPdfConverter(),
            $historyRepository,
            new SlackClient(
                new Client(['handler' => $handlerStack]),
                'xoxb-example-bot-token',
            ),
            'example-mailbox',
        );

        $result = $service->process();

        self::assertSame(
            ['success' => true, 'failure_count' => 0, 'failure_details' => []],
            $result,
        );
        self::assertCount(0, $requestHistory);
    }

    public function testNullChannelIdRetriesMoveWithoutPostingToSlack(): void
    {
        $mailRuleRepository = $this->createStub(MailRuleRepository::class);
        $mailRuleRepository->method('findEnabledRules')->willReturn([
            [
                'target_from' => 'example-sender',
                'to_folder' => 'ExampleArchive',
                'channel_id' => null,
                'user_name' => null,
                'icon_url' => null,
                'prefix_format' => null,
            ],
        ]);
        $requestHistory = [];
        $handlerStack = HandlerStack::create(new MockHandler());
        $handlerStack->push(Middleware::history($requestHistory));
        $slackClient = new SlackClient(
            new Client(['handler' => $handlerStack]),
            'xoxb-example-bot-token',
        );

        $firstMailbox = $this->createMock(ImapMailbox::class);
        $firstMailbox->expects(self::once())->method('connect');
        $firstMailbox->method('getUidValidity')->willReturn(123456);
        $firstMailbox->method('searchMessages')->willReturn([
            [
                'uid' => 101,
                'sender' => 'example-sender@example.test',
                'subject' => 'Example received message.',
            ],
        ]);
        $firstMailbox->expects(self::never())->method('readMessage');
        $firstMailbox
            ->expects(self::once())
            ->method('markMessageAsSeen')
            ->with(101);
        $firstMailbox
            ->expects(self::once())
            ->method('moveMessage')
            ->willThrowException(
                new RuntimeException('IMAP message move failed.'),
            );
        $firstMailbox->expects(self::once())->method('disconnect');
        $firstHistoryRepository = $this->createMock(
            MailProcessingHistoryRepository::class,
        );
        $firstHistoryRepository->method('find')->willReturn(null);
        $firstHistoryRepository
            ->expects(self::never())
            ->method('recordSlackPosted');
        $firstHistoryRepository
            ->expects(self::never())
            ->method('markCompleted');
        $firstService = new MailProcessingService(
            $mailRuleRepository,
            $firstMailbox,
            new MimeMessageDecoder(),
            new HtmlToPdfConverter(),
            $firstHistoryRepository,
            $slackClient,
            'example-mailbox',
        );

        self::assertSame(
            [
                'success' => false,
                'failure_count' => 1,
                'failure_details' => [
                    ['stage' => 'mail_move', 'reason' => 'operation_failed', 'count' => 1],
                ],
            ],
            $firstService->process(),
        );

        $secondMailbox = $this->createMock(ImapMailbox::class);
        $secondMailbox->expects(self::once())->method('connect');
        $secondMailbox->method('getUidValidity')->willReturn(123456);
        $secondMailbox->method('searchMessages')->willReturn([
            [
                'uid' => 101,
                'sender' => 'example-sender@example.test',
                'subject' => 'Example received message.',
            ],
        ]);
        $secondMailbox->expects(self::never())->method('readMessage');
        $secondMailbox
            ->expects(self::once())
            ->method('markMessageAsSeen')
            ->with(101);
        $secondMailbox
            ->expects(self::once())
            ->method('moveMessage')
            ->with(101, 'ExampleArchive');
        $secondMailbox->expects(self::once())->method('disconnect');
        $secondHistoryRepository = $this->createMock(
            MailProcessingHistoryRepository::class,
        );
        $secondHistoryRepository->method('find')->willReturn(null);
        $secondHistoryRepository
            ->expects(self::never())
            ->method('recordSlackPosted');
        $secondHistoryRepository
            ->expects(self::once())
            ->method('markCompleted')
            ->with('example-mailbox', 123456, 101);
        $secondService = new MailProcessingService(
            $mailRuleRepository,
            $secondMailbox,
            new MimeMessageDecoder(),
            new HtmlToPdfConverter(),
            $secondHistoryRepository,
            $slackClient,
            'example-mailbox',
        );

        self::assertSame(
            ['success' => true, 'failure_count' => 0, 'failure_details' => []],
            $secondService->process(),
        );
        self::assertCount(0, $requestHistory);
    }

    /**
     * @return MockHandler
     */
    private function successfulPdfUploadHandler(): MockHandler
    {
        return new MockHandler([
            new Response(
                200,
                [],
                json_encode(
                    [
                        'ok' => true,
                        'upload_url' => 'https://files.slack.com/upload/v1/'
                            . 'example-upload',
                        'file_id' => 'F0000000001',
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            ),
            new Response(200, [], 'OK'),
            new Response(
                200,
                [],
                json_encode(
                    [
                        'ok' => true,
                        'files' => [
                            ['id' => 'F0000000001', 'title' => 'mail.pdf'],
                        ],
                    ],
                    JSON_THROW_ON_ERROR,
                ),
            ),
        ]);
    }

    public function testHtmlAndPlainMailIsPostedAsPdfFile(): void
    {
        $imageContent = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwC'
                . 'AAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            true,
        );
        self::assertIsString($imageContent);
        $mailRuleRepository = $this->createStub(MailRuleRepository::class);
        $mailRuleRepository->method('findEnabledRules')->willReturn([
            [
                'target_from' => 'example-sender',
                'to_folder' => 'ExampleArchive',
                'channel_id' => 'C0000000000',
                'user_name' => 'Example Forwarder',
                'icon_url' => 'https://example.test/icon.png',
                'prefix_format' => '',
            ],
        ]);
        $mailbox = $this->createMock(ImapMailbox::class);
        $mailbox->expects(self::once())->method('connect');
        $mailbox->method('getUidValidity')->willReturn(123456);
        $mailbox->method('searchMessages')->willReturn([
            [
                'uid' => 101,
                'sender' => 'example-sender@example.test',
                'subject' => 'Example received message.',
            ],
        ]);
        $mailbox->method('readMessage')->willReturn([
            'subject' => 'Example subject.',
            'body' => 'Example plain body.',
            'html_body' => '<p><img src="cid:logo@example.test">'
                . 'Example HTML body.</p>',
            'inline_images' => [
                'logo@example.test' => [
                    'content_type' => 'image/png',
                    'content' => $imageContent,
                ],
            ],
            'received_at' => $this->exampleReceivedAt(),
        ]);
        $mailbox
            ->expects(self::once())
            ->method('markMessageAsSeen')
            ->with(101);
        $mailbox
            ->expects(self::once())
            ->method('moveMessage')
            ->with(101, 'ExampleArchive');
        $mailbox->expects(self::once())->method('disconnect');
        $historyRepository = $this->createMock(
            MailProcessingHistoryRepository::class,
        );
        $historyRepository->method('find')->willReturn(null);
        $historyRepository
            ->expects(self::once())
            ->method('recordSlackPosted')
            ->with('example-mailbox', 123456, 101, 'F0000000001');
        $historyRepository
            ->expects(self::once())
            ->method('markCompleted')
            ->with('example-mailbox', 123456, 101);
        $requestHistory = [];
        $handlerStack = HandlerStack::create(
            $this->successfulPdfUploadHandler(),
        );
        $handlerStack->push(Middleware::history($requestHistory));
        $service = new MailProcessingService(
            $mailRuleRepository,
            $mailbox,
            new MimeMessageDecoder(),
            new HtmlToPdfConverter(),
            $historyRepository,
            new SlackClient(
                new Client(['handler' => $handlerStack]),
                'xoxb-example-bot-token',
            ),
            'example-mailbox',
        );

        $result = $service->process();

        self::assertSame(
            ['success' => true, 'failure_count' => 0, 'failure_details' => []],
            $result,
        );
        self::assertCount(3, $requestHistory);
        self::assertSame(
            'https://slack.com/api/files.getUploadURLExternal',
            (string) $requestHistory[0]['request']->getUri(),
        );
        self::assertSame(
            'https://files.slack.com/upload/v1/example-upload',
            (string) $requestHistory[1]['request']->getUri(),
        );
        self::assertStringStartsWith(
            '%PDF-',
            (string) $requestHistory[1]['request']->getBody(),
        );
        self::assertStringContainsString(
            '/Subtype /Image',
            (string) $requestHistory[1]['request']->getBody(),
        );
        self::assertSame(
            'https://slack.com/api/files.completeUploadExternal',
            (string) $requestHistory[2]['request']->getUri(),
        );
        $completeUploadBody = (string) $requestHistory[2]['request']
            ->getBody();
        self::assertStringContainsString(
            '件名：Example subject.',
            $completeUploadBody,
        );
        self::assertStringContainsString(
            'Example Forwarder',
            $completeUploadBody,
        );
        self::assertStringContainsString(
            'C0000000000',
            $completeUploadBody,
        );
    }

    public function testHtmlOnlyMailIsPostedAsPdfFile(): void
    {
        $mailRuleRepository = $this->createStub(MailRuleRepository::class);
        $mailRuleRepository->method('findEnabledRules')->willReturn([
            [
                'target_from' => 'example-sender',
                'to_folder' => 'ExampleArchive',
                'channel_id' => 'C0000000000',
                'user_name' => 'Example Forwarder',
                'icon_url' => 'https://example.test/icon.png',
                'prefix_format' => '',
            ],
        ]);
        $mailbox = $this->createMock(ImapMailbox::class);
        $mailbox->expects(self::once())->method('connect');
        $mailbox->method('getUidValidity')->willReturn(123456);
        $mailbox->method('searchMessages')->willReturn([
            [
                'uid' => 101,
                'sender' => 'example-sender@example.test',
                'subject' => 'Example received message.',
            ],
        ]);
        $mailbox->method('readMessage')->willReturn([
            'subject' => 'Example subject.',
            'body' => '',
            'html_body' => '<p>Example HTML only body.</p>',
            'received_at' => $this->exampleReceivedAt(),
        ]);
        $mailbox
            ->expects(self::once())
            ->method('markMessageAsSeen')
            ->with(101);
        $mailbox
            ->expects(self::once())
            ->method('moveMessage')
            ->with(101, 'ExampleArchive');
        $mailbox->expects(self::once())->method('disconnect');
        $historyRepository = $this->createMock(
            MailProcessingHistoryRepository::class,
        );
        $historyRepository->method('find')->willReturn(null);
        $historyRepository
            ->expects(self::once())
            ->method('recordSlackPosted')
            ->with('example-mailbox', 123456, 101, 'F0000000001');
        $historyRepository
            ->expects(self::once())
            ->method('markCompleted')
            ->with('example-mailbox', 123456, 101);
        $requestHistory = [];
        $handlerStack = HandlerStack::create(
            $this->successfulPdfUploadHandler(),
        );
        $handlerStack->push(Middleware::history($requestHistory));
        $service = new MailProcessingService(
            $mailRuleRepository,
            $mailbox,
            new MimeMessageDecoder(),
            new HtmlToPdfConverter(),
            $historyRepository,
            new SlackClient(
                new Client(['handler' => $handlerStack]),
                'xoxb-example-bot-token',
            ),
            'example-mailbox',
        );

        self::assertSame(
            ['success' => true, 'failure_count' => 0, 'failure_details' => []],
            $service->process(),
        );
        self::assertCount(3, $requestHistory);
    }

    public function testPdfUploadFailureDoesNotMoveMessage(): void
    {
        $mailRuleRepository = $this->createStub(MailRuleRepository::class);
        $mailRuleRepository->method('findEnabledRules')->willReturn([
            [
                'target_from' => 'example-sender',
                'to_folder' => 'ExampleArchive',
                'channel_id' => 'C0000000000',
                'user_name' => 'Example Forwarder',
                'icon_url' => 'https://example.test/icon.png',
                'prefix_format' => '',
            ],
        ]);
        $mailbox = $this->createMock(ImapMailbox::class);
        $mailbox->expects(self::once())->method('connect');
        $mailbox->method('getUidValidity')->willReturn(123456);
        $mailbox->method('searchMessages')->willReturn([
            [
                'uid' => 101,
                'sender' => 'example-sender@example.test',
                'subject' => 'Example received message.',
            ],
        ]);
        $mailbox->method('readMessage')->willReturn([
            'subject' => 'Example subject.',
            'body' => '',
            'html_body' => '<p>Example HTML body.</p>',
            'received_at' => $this->exampleReceivedAt(),
        ]);
        $mailbox->expects(self::never())->method('markMessageAsSeen');
        $mailbox->expects(self::never())->method('moveMessage');
        $mailbox->expects(self::once())->method('disconnect');
        $historyRepository = $this->createMock(
            MailProcessingHistoryRepository::class,
        );
        $historyRepository->method('find')->willReturn(null);
        $historyRepository
            ->expects(self::never())
            ->method('recordSlackPosted');
        $historyRepository->expects(self::never())->method('markCompleted');
        $service = new MailProcessingService(
            $mailRuleRepository,
            $mailbox,
            new MimeMessageDecoder(),
            new HtmlToPdfConverter(),
            $historyRepository,
            new SlackClient(
                new Client([
                    'handler' => new MockHandler([
                        new Response(
                            200,
                            [],
                            '{"ok":false,"error":"invalid_auth"}',
                        ),
                    ]),
                ]),
                'xoxb-example-bot-token',
            ),
            'example-mailbox',
        );

        self::assertSame(
            [
                'success' => false,
                'failure_count' => 1,
                'failure_details' => [
                    ['stage' => 'slack_upload_url', 'reason' => 'invalid_auth', 'count' => 1],
                ],
            ],
            $service->process(),
        );
    }

    public function testRetryAfterMoveFailureDoesNotRepostPdf(): void
    {
        $mailRuleRepository = $this->createStub(MailRuleRepository::class);
        $mailRuleRepository->method('findEnabledRules')->willReturn([
            [
                'target_from' => 'example-sender',
                'to_folder' => 'ExampleArchive',
                'channel_id' => 'C0000000000',
                'user_name' => 'Example Forwarder',
                'icon_url' => 'https://example.test/icon.png',
                'prefix_format' => '',
            ],
        ]);
        $mailbox = $this->createMock(ImapMailbox::class);
        $mailbox->expects(self::once())->method('connect');
        $mailbox->method('getUidValidity')->willReturn(123456);
        $mailbox->method('searchMessages')->willReturn([
            [
                'uid' => 101,
                'sender' => 'example-sender@example.test',
                'subject' => 'Example received message.',
            ],
        ]);
        $mailbox->expects(self::never())->method('readMessage');
        $mailbox
            ->expects(self::once())
            ->method('markMessageAsSeen')
            ->with(101);
        $mailbox
            ->expects(self::once())
            ->method('moveMessage')
            ->with(101, 'ExampleArchive');
        $mailbox->expects(self::once())->method('disconnect');
        $historyRepository = $this->createMock(
            MailProcessingHistoryRepository::class,
        );
        $historyRepository->method('find')->willReturn([
            'slack_posted' => true,
            'completed' => false,
            'slack_timestamp' => 'F0000000001',
        ]);
        $historyRepository
            ->expects(self::never())
            ->method('recordSlackPosted');
        $historyRepository
            ->expects(self::once())
            ->method('markCompleted')
            ->with('example-mailbox', 123456, 101);
        $requestHistory = [];
        $handlerStack = HandlerStack::create(new MockHandler());
        $handlerStack->push(Middleware::history($requestHistory));
        $service = new MailProcessingService(
            $mailRuleRepository,
            $mailbox,
            new MimeMessageDecoder(),
            new HtmlToPdfConverter(),
            $historyRepository,
            new SlackClient(
                new Client(['handler' => $handlerStack]),
                'xoxb-example-bot-token',
            ),
            'example-mailbox',
        );

        self::assertSame(
            ['success' => true, 'failure_count' => 0, 'failure_details' => []],
            $service->process(),
        );
        self::assertCount(0, $requestHistory);
    }

    public function testCountsPdfFailuresByStageAndReasonAndContinuesProcessing(): void
    {
        $mailRuleRepository = $this->createStub(MailRuleRepository::class);
        $mailRuleRepository->method('findEnabledRules')->willReturn([
            [
                'target_from' => 'example-sender',
                'to_folder' => 'ExampleArchive',
                'channel_id' => 'C0000000000',
                'user_name' => 'Example Forwarder',
                'icon_url' => 'https://example.test/icon.png',
                'prefix_format' => '',
            ],
        ]);
        $mailbox = $this->createMock(ImapMailbox::class);
        $mailbox->expects(self::once())->method('connect');
        $mailbox->method('getUidValidity')->willReturn(123456);
        $mailbox->method('searchMessages')->willReturn([
            [
                'uid' => 101,
                'sender' => 'example-sender@example.test',
                'subject' => 'Example oversized message.',
            ],
            [
                'uid' => 103,
                'sender' => 'example-sender@example.test',
                'subject' => 'Example message with a table cell outside a table.',
            ],
            [
                'uid' => 104,
                'sender' => 'example-sender@example.test',
                'subject' => 'Another example message with a table cell outside a table.',
            ],
            [
                'uid' => 105,
                'sender' => 'example-sender@example.test',
                'subject' => 'Example message with a table row displayed as a block.',
            ],
            [
                'uid' => 102,
                'sender' => 'example-sender@example.test',
                'subject' => 'Example normal message.',
            ],
        ]);
        $mailbox
            ->expects(self::exactly(5))
            ->method('readMessage')
            ->willReturnCallback(
                function (
                    int $uid,
                    MimeMessageDecoder $decoder,
                ): array {
                    if ($uid === 101) {
                        return [
                            'subject' => 'Example oversized subject.',
                            'body' => '',
                            'html_body' => '<html><body><p>'
                                . str_repeat('a', 5_000_000)
                                . '</p></body></html>',
                            'received_at' => $this->exampleReceivedAt(),
                        ];
                    }

                    if ($uid !== 102) {
                        $sensitiveText = 'Example body example-sender@example.test example-secret';

                        return [
                            'subject' => 'Example confidential subject.',
                            'body' => $sensitiveText,
                            'html_body' => match ($uid) {
                                103, 104 => '<p style="display:table-cell">' . $sensitiveText . '</p>',
                                105 => '<table><tr style="display:block"><td>'
                                    . $sensitiveText . '</td></tr></table>',
                            },
                            'received_at' => $this->exampleReceivedAt(),
                        ];
                    }

                    return [
                        'subject' => 'Example normal subject.',
                        'body' => 'Example normal body.',
                        'html_body' => '',
                        'received_at' => $this->exampleReceivedAt(),
                    ];
                },
            );
        $mailbox
            ->expects(self::once())
            ->method('markMessageAsSeen')
            ->with(102);
        $mailbox
            ->expects(self::once())
            ->method('moveMessage')
            ->with(102, 'ExampleArchive');
        $mailbox->expects(self::once())->method('disconnect');
        $historyRepository = $this->createMock(
            MailProcessingHistoryRepository::class,
        );
        $historyRepository
            ->expects(self::exactly(5))
            ->method('find')
            ->willReturn(null);
        $historyRepository
            ->expects(self::once())
            ->method('recordSlackPosted')
            ->with(
                'example-mailbox',
                123456,
                102,
                '1234567890.123456',
            );
        $historyRepository
            ->expects(self::once())
            ->method('markCompleted')
            ->with('example-mailbox', 123456, 102);
        $requestHistory = [];
        $mockHandler = new MockHandler([
            new Response(
                200,
                [],
                '{"ok":true,"ts":"1234567890.123456"}',
            ),
        ]);
        $handlerStack = HandlerStack::create($mockHandler);
        $handlerStack->push(Middleware::history($requestHistory));
        $service = new MailProcessingService(
            $mailRuleRepository,
            $mailbox,
            new MimeMessageDecoder(),
            new HtmlToPdfConverter(),
            $historyRepository,
            new SlackClient(
                new Client(['handler' => $handlerStack]),
                'xoxb-example-bot-token',
            ),
            'example-mailbox',
        );

        $result = $service->process();
        self::assertSame(
            [
                'success' => false,
                'failure_count' => 4,
                'failure_details' => [
                    ['stage' => 'pdf_generation', 'reason' => 'html_too_large', 'count' => 1],
                    ['stage' => 'pdf_render', 'reason' => 'parent_table_missing', 'count' => 2],
                    ['stage' => 'pdf_render', 'reason' => 'table_frame_missing', 'count' => 1],
                ],
            ],
            $result,
        );
        self::assertSame(
            $result['failure_count'],
            array_sum(array_column($result['failure_details'], 'count')),
        );
        self::assertCount(1, $requestHistory);
        self::assertStringContainsString(
            'Example normal subject.',
            (string) $requestHistory[0]['request']->getBody(),
        );
    }
}
