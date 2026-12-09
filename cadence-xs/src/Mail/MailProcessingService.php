<?php

declare(strict_types=1);

namespace Bvlion\CadenceXs\Mail;

use Bvlion\CadenceXs\Slack\SlackClient;
use Bvlion\CadenceXs\Slack\SlackRequestException;
use DateTimeImmutable;
use PDOException;
use RuntimeException;
use Throwable;

final class MailProcessingService
{
    private const PDF_FILENAME = 'mail.pdf';

    private LegacyDateFormatConverter $dateFormatConverter;

    public function __construct(
        private MailRuleRepository $mailRuleRepository,
        private ImapMailbox $mailbox,
        private MimeMessageDecoder $mimeMessageDecoder,
        private HtmlToPdfConverter $htmlToPdfConverter,
        private MailProcessingHistoryRepository $historyRepository,
        private SlackClient $slackClient,
        private string $mailboxIdentifier,
    ) {
        $this->dateFormatConverter = new LegacyDateFormatConverter();
    }

    /**
     * @return array{
     *     success: bool,
     *     failure_count: int,
     *     failure_details: list<array{stage: string, reason: string, count: int}>
     * }
     */
    public function process(): array
    {
        $failureCount = 0;
        $failureDetails = [];
        $matchedUids = [];
        $isMailboxConnected = false;
        $stage = 'rule_read';

        try {
            $rules = $this->mailRuleRepository->findEnabledRules();

            if ($rules === []) {
                return ['success' => true, 'failure_count' => 0, 'failure_details' => []];
            }

            $stage = 'mailbox_connect';
            $this->mailbox->connect(false, false);
            $isMailboxConnected = true;

            $stage = 'mailbox_reference';
            $uidValidity = $this->mailbox->getUidValidity();
            $stage = 'mail_search';
            $messages = $this->mailbox->searchMessages();

            foreach ($rules as $rule) {
                if ($rule['target_from'] === '') {
                    continue;
                }

                foreach ($messages as $message) {
                    if (isset($matchedUids[$message['uid']])) {
                        continue;
                    }

                    $stage = 'rule_match';
                    if (
                        mb_stripos(
                            $message['sender'],
                            $rule['target_from'],
                        ) === false
                        && mb_stripos(
                            $message['subject'],
                            $rule['target_from'],
                        ) === false
                    ) {
                        continue;
                    }

                    $matchedUids[$message['uid']] = true;

                    try {
                        $stage = 'history_read';
                        $history = $this->historyRepository->find(
                            $this->mailboxIdentifier,
                            $uidValidity,
                            $message['uid'],
                        );

                        if (($history['completed'] ?? false) === true) {
                            continue;
                        }

                        if (
                            ($history['slack_posted'] ?? false) !== true
                            && $rule['channel_id'] !== null
                        ) {
                            $slackTimestamp = $this->postToSlack(
                                $message['uid'],
                                $rule,
                                $stage,
                            );
                            $stage = 'history_record_slack_post';
                            $this->historyRepository->recordSlackPosted(
                                $this->mailboxIdentifier,
                                $uidValidity,
                                $message['uid'],
                                $slackTimestamp,
                            );
                        }

                        $stage = 'mail_mark_seen';
                        $this->mailbox->markMessageAsSeen($message['uid']);
                        $stage = 'mail_move';
                        $this->mailbox->moveMessage(
                            $message['uid'],
                            $rule['to_folder'],
                        );
                        $stage = 'history_mark_completed';
                        $this->historyRepository->markCompleted(
                            $this->mailboxIdentifier,
                            $uidValidity,
                            $message['uid'],
                        );
                    } catch (RuntimeException $exception) {
                        $exceptionMessage = $exception->getMessage();
                        $reason = match ($stage) {
                            'mail_read' => match ($exceptionMessage) {
                                'IMAP message body fetch failed.' => 'body_fetch_failed',
                                'Mail part exceeds the maximum allowed size before decoding.',
                                'Mail part exceeds the maximum allowed size after decoding.' => 'mail_part_too_large',
                                default => 'message_read_failed',
                            },
                            'slack_display_data' => 'display_data_missing',
                            'slack_display_name' => 'display_name_format_failed',
                            'pdf_generation' => match ($exceptionMessage) {
                                'HTML body exceeds the maximum size allowed for PDF conversion.' => 'html_too_large',
                                default => 'conversion_failed',
                            },
                            'history_read', 'history_record_slack_post', 'history_mark_completed' => match (true) {
                                $exceptionMessage === 'Database connection failed.' => 'database_connection_failed',
                                $exception instanceof PDOException => 'database_query_failed',
                                default => 'operation_failed',
                            },
                            default => 'operation_failed',
                        };
                        if ($exception instanceof SlackRequestException) {
                            $stage = $exception->stage ?? $stage;
                            $reason = $exception->reason;
                        } elseif ($stage === 'pdf_generation' && $exception instanceof PdfConversionException) {
                            $stage = $exception->stage;
                            $reason = $exception->reason;
                        }

                        $failureKey = $stage . ':' . $reason;
                        $failureDetails[$failureKey] ??= ['stage' => $stage, 'reason' => $reason, 'count' => 0];
                        $failureDetails[$failureKey]['count']++;
                        $failureCount++;
                    }
                }
            }
        } catch (Throwable $exception) {
            error_log('cadence-xs mail processing failed at ' . $stage);

            throw $exception;
        } finally {
            if ($isMailboxConnected) {
                try {
                    $this->mailbox->disconnect();
                } catch (Throwable $exception) {
                    error_log('cadence-xs mail processing failed at mailbox_disconnect');

                    throw $exception;
                }
            }
        }

        return [
            'success' => $failureCount === 0,
            'failure_count' => $failureCount,
            'failure_details' => array_values($failureDetails),
        ];
    }

    /**
     * @param array{
     *     target_from: string,
     *     to_folder: string,
     *     channel_id: string|null,
     *     user_name: string|null,
     *     icon_url: string|null,
     *     prefix_format: string|null
     * } $rule
     */
    private function postToSlack(int $uid, array $rule, string &$stage): string
    {
        $stage = 'mail_read';
        $content = $this->mailbox->readMessage(
            $uid,
            $this->mimeMessageDecoder,
        );

        $stage = 'slack_display_data';
        if (!is_string($rule['user_name']) || !is_string($rule['icon_url'])) {
            throw new RuntimeException(
                'Mail rule is missing Slack display data.',
            );
        }

        $stage = 'slack_display_name';
        $displayName = $this->buildSlackDisplayName(
            $rule['user_name'],
            $rule['prefix_format'],
            $content['received_at'],
        );

        if ($content['html_body'] !== '') {
            $stage = 'pdf_generation';
            $pdf = $this->htmlToPdfConverter->convert(
                $content['html_body'],
                $content['inline_images'] ?? [],
            );

            $stage = 'slack_file_share';

            return $this->slackClient->postPdfFile(
                $rule['channel_id'],
                self::PDF_FILENAME,
                $pdf,
                sprintf('件名：%s', $content['subject']),
                $displayName,
                $rule['icon_url'],
            );
        }

        $stage = 'slack_post';

        return $this->slackClient->postCustomMessage(
            $rule['channel_id'],
            sprintf(
                "件名：%s\n----------\n%s\n----------",
                $content['subject'],
                $content['body'],
            ),
            $displayName,
            $rule['icon_url'],
        );
    }

    /**
     * Reproduces BvlionBatch4's Mail#getSlackUserName(): the display
     * name is the plain user_name when prefix_format is empty, or
     * user_name with the mail's received date appended (formatted per
     * prefix_format) otherwise. As in the old implementation, when the
     * received date cannot be determined this silently falls back to
     * the plain user_name instead of failing the mail.
     */
    private function buildSlackDisplayName(
        string $userName,
        ?string $prefixFormat,
        ?DateTimeImmutable $receivedAt,
    ): string {
        if ($prefixFormat === null || $prefixFormat === '' || $receivedAt === null) {
            return $userName;
        }

        return $userName . $this->dateFormatConverter->format(
            $receivedAt,
            $prefixFormat,
        );
    }
}
