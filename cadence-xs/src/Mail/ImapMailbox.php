<?php

declare(strict_types=1);

namespace Bvlion\CadenceXs\Mail;

use DateTimeImmutable;
use DateTimeZone;
use IMAP\Connection;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

class ImapMailbox
{
    private const FOLDER = 'INBOX';
    private const RECEIVED_AT_TIMEZONE = 'Asia/Tokyo';

    /** @var Connection|null */
    private ?object $connection = null;
    private string $mailbox;

    public function __construct(
        private string $host,
        private int $port,
        private string $username,
        #[\SensitiveParameter] private string $password,
        private LoggerInterface $logger = new NullLogger(),
    ) {
        $this->mailbox = sprintf(
            '{%s:%d/imap/ssl}%s',
            $this->host,
            $this->port,
            self::FOLDER,
        );
    }

    public function connect(
        bool $shouldUseReadOnly = true,
    ): void {
        imap_errors();
        imap_alerts();

        $connection = @imap_open(
            $this->mailbox,
            $this->username,
            $this->password,
            $shouldUseReadOnly ? OP_READONLY : 0,
            1,
        );

        if ($connection === false) {
            $diagnostics = implode(' | ', [...(imap_errors() ?: []), ...(imap_alerts() ?: [])]);
            if ($this->password !== '') {
                $diagnostics = str_replace($this->password, '[REDACTED]', $diagnostics);
            }

            throw new RuntimeException('IMAP connection failed.' . ($diagnostics === '' ? '' : ' ' . $diagnostics));
        }

        $this->connection = $connection;
    }

    public function getUidValidity(): int
    {
        if ($this->connection === null) {
            throw new RuntimeException('IMAP folder reference failed.');
        }

        $status = @imap_status(
            $this->connection,
            $this->mailbox,
            SA_UIDVALIDITY,
        );

        if (
            $status === false
            || !isset($status->uidvalidity)
            || (int) $status->uidvalidity <= 0
        ) {
            $diagnostics = implode(' | ', [...(imap_errors() ?: []), ...(imap_alerts() ?: [])]);

            throw new RuntimeException(
                'IMAP folder reference failed.' . ($diagnostics === '' ? '' : ' ' . $diagnostics),
            );
        }

        return (int) $status->uidvalidity;
    }

    /**
     * @return list<array{uid: int, sender: string, subject: string}>
     */
    public function searchMessages(): array
    {
        if ($this->connection === null) {
            throw new RuntimeException('IMAP search failed.');
        }

        $messageCount = @imap_num_msg($this->connection);

        if ($messageCount === false) {
            $diagnostics = implode(' | ', [...(imap_errors() ?: []), ...(imap_alerts() ?: [])]);

            throw new RuntimeException('IMAP search failed.' . ($diagnostics === '' ? '' : ' ' . $diagnostics));
        }

        if ($messageCount === 0) {
            return [];
        }

        $messageUids = @imap_search(
            $this->connection,
            'ALL',
            SE_UID,
        );

        if ($messageUids === false) {
            $diagnostics = implode(' | ', [...(imap_errors() ?: []), ...(imap_alerts() ?: [])]);

            throw new RuntimeException('IMAP search failed.' . ($diagnostics === '' ? '' : ' ' . $diagnostics));
        }

        $messages = [];

        foreach ($messageUids as $messageUid) {
            $overview = @imap_fetch_overview(
                $this->connection,
                (string) $messageUid,
                FT_UID,
            );

            if ($overview === false || !isset($overview[0])) {
                $diagnostics = implode(' | ', [...(imap_errors() ?: []), ...(imap_alerts() ?: [])]);

                throw new RuntimeException('IMAP search failed.' . ($diagnostics === '' ? '' : ' ' . $diagnostics));
            }

            $messages[] = [
                'uid' => (int) $messageUid,
                'sender' => imap_utf8((string) ($overview[0]->from ?? '')),
                'subject' => imap_utf8(
                    (string) ($overview[0]->subject ?? ''),
                ),
            ];
        }

        return $messages;
    }

    /**
     * @return array{
     *     subject: string,
     *     body: string,
     *     html_body: string,
     *     inline_images: array<
     *         string,
     *         array{content_type: string, content: string}
     *     >,
     *     received_at: DateTimeImmutable|null
     * }
     */
    public function readMessage(
        int $uid,
        MimeMessageDecoder $decoder,
    ): array {
        if ($this->connection === null) {
            throw new RuntimeException('IMAP message read failed.');
        }

        $overview = @imap_fetch_overview(
            $this->connection,
            (string) $uid,
            FT_UID,
        );
        $structure = @imap_fetchstructure(
            $this->connection,
            $uid,
            FT_UID,
        );

        if (
            $overview === false
            || !isset($overview[0])
            || $structure === false
        ) {
            $diagnostics = implode(' | ', [...(imap_errors() ?: []), ...(imap_alerts() ?: [])]);

            throw new RuntimeException('IMAP message read failed.' . ($diagnostics === '' ? '' : ' ' . $diagnostics));
        }

        $bodyFetcher = function (string $section) use ($uid): string|false {
            $body = @imap_fetchbody($this->connection, $uid, $section, FT_UID | FT_PEEK);

            if ($body === false) {
                $diagnostics = implode(' | ', [...(imap_errors() ?: []), ...(imap_alerts() ?: [])]);

                $this->logger->warning('IMAP message body fetch failed.', [
                    'exception' => new RuntimeException($diagnostics),
                ]);
            }

            return $body;
        };
        $body = $decoder->decodeBody($structure, $bodyFetcher, $this->logger);
        $inlineImages = [];
        $htmlBody = $decoder->decodeHtmlBody(
            $structure,
            $bodyFetcher,
            $inlineImages,
            $this->logger,
        );

        return [
            'subject' => $decoder->decodeSubject(
                (string) ($overview[0]->subject ?? ''),
                $this->logger,
            ),
            'body' => $body,
            'html_body' => $htmlBody,
            'inline_images' => $inlineImages,
            'received_at' => $this->extractReceivedAt($overview[0]),
        ];
    }

    /**
     * Extracts the message arrival date. imap_fetch_overview()'s
     * `udate` is documented as the UNIX timestamp of the arrival
     * date, i.e. the IMAP server's INTERNALDATE -- the same value
     * JavaMail's Message::getReceivedDate() reads for IMAP messages.
     * The `date` field (from the Date header) is a different value
     * and is not used here.
     */
    private function extractReceivedAt(object $overview): ?DateTimeImmutable
    {
        $udate = $overview->udate ?? null;

        if (!is_numeric($udate)) {
            return null;
        }

        return (new DateTimeImmutable('@' . (int) $udate))
            ->setTimezone(new DateTimeZone(self::RECEIVED_AT_TIMEZONE));
    }

    public function markMessageAsSeen(int $uid): void
    {
        if ($this->connection === null) {
            throw new RuntimeException('IMAP message update failed.');
        }

        imap_errors();
        imap_alerts();

        @imap_setflag_full(
            $this->connection,
            (string) $uid,
            '\\Seen',
            ST_UID,
        );

        $updateErrors = imap_errors();
        $updateAlerts = imap_alerts();
        $overview = @imap_fetch_overview(
            $this->connection,
            (string) $uid,
            FT_UID,
        );
        $verificationErrors = imap_errors();
        $verificationAlerts = imap_alerts();

        if (
            is_array($updateErrors)
            || is_array($verificationErrors)
            || $overview === false
            || !isset($overview[0])
            || (int) ($overview[0]->seen ?? 0) !== 1
        ) {
            $diagnostics = implode(' | ', [
                ...($updateErrors ?: []),
                ...($updateAlerts ?: []),
                ...($verificationErrors ?: []),
                ...($verificationAlerts ?: []),
            ]);

            throw new RuntimeException('IMAP message update failed.' . ($diagnostics === '' ? '' : ' ' . $diagnostics));
        }
    }

    public function moveMessage(int $uid, string $toFolder): void
    {
        if ($this->connection === null) {
            throw new RuntimeException('IMAP message move failed.');
        }

        imap_errors();
        imap_alerts();

        $encodedToFolder = mb_convert_encoding(
            $toFolder,
            'UTF7-IMAP',
            'UTF-8',
        );

        $moved = @imap_mail_move(
            $this->connection,
            (string) $uid,
            self::FOLDER . '.' . $encodedToFolder,
            CP_UID,
        );
        $moveErrors = imap_errors();
        $moveAlerts = imap_alerts();

        if ($moved === false || is_array($moveErrors)) {
            $diagnostics = implode(' | ', [...($moveErrors ?: []), ...($moveAlerts ?: [])]);

            throw new RuntimeException('IMAP message move failed.' . ($diagnostics === '' ? '' : ' ' . $diagnostics));
        }

        @imap_expunge($this->connection);
        $expungeErrors = imap_errors();
        $expungeAlerts = imap_alerts();

        if (is_array($expungeErrors)) {
            $diagnostics = implode(' | ', [...$expungeErrors, ...($expungeAlerts ?: [])]);

            throw new RuntimeException('IMAP message move failed.' . ($diagnostics === '' ? '' : ' ' . $diagnostics));
        }
    }

    public function disconnect(): void
    {
        $isClosed = true;
        if ($this->connection !== null) {
            $isClosed = @imap_close($this->connection);
            $this->connection = null;
        }

        $errors = imap_errors();
        $alerts = imap_alerts();
        if ($isClosed === false) {
            $this->logger->warning('IMAP disconnect failed.', [
                'exception' => new RuntimeException(implode(' | ', [...($errors ?: []), ...($alerts ?: [])])),
            ]);
        }
    }
}
