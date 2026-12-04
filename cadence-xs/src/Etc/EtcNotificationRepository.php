<?php

declare(strict_types=1);

namespace Bvlion\CadenceXs\Etc;

use DateTimeImmutable;
use PDO;

final class EtcNotificationRepository
{
    public function __construct(private PDO $connection)
    {
    }

    public function findLatestHash(): ?string
    {
        $hash = $this->connection->query(
            'SELECT usage_hash FROM etc_notification_history ORDER BY notified_at DESC LIMIT 1',
        )->fetchColumn();

        return $hash === false ? null : $hash;
    }

    public function recordHash(string $hash, ?string $notifiedAt = null): void
    {
        $statement = $this->connection->prepare(
            <<<'SQL'
                INSERT INTO etc_notification_history (usage_hash, notified_at)
                VALUES (:usage_hash, COALESCE(:notified_at, UTC_TIMESTAMP(6)))
                ON DUPLICATE KEY UPDATE notified_at = GREATEST(notified_at, VALUES(notified_at))
                SQL,
        );
        $statement->execute(['usage_hash' => $hash, 'notified_at' => $notifiedAt]);
    }

    public function recordExecution(
        DateTimeImmutable $startedAt,
        bool $shouldCheck,
        bool $hasAcquiredCsv,
        ?string $failureReason,
        ?string $notificationError,
        int $elapsedMilliseconds,
    ): void {
        $statement = $this->connection->prepare(
            <<<'SQL'
                INSERT INTO etc_execution_log (
                    started_at, is_check, is_csv_acquired, exit_code,
                    failure_reason, notification_error, elapsed_milliseconds
                ) VALUES (
                    :started_at, :is_check, :is_csv_acquired, :exit_code,
                    :failure_reason, :notification_error, :elapsed_milliseconds
                )
                SQL,
        );
        $statement->execute([
            'started_at' => $startedAt->format('Y-m-d H:i:s.u'),
            'is_check' => (int) $shouldCheck,
            'is_csv_acquired' => (int) $hasAcquiredCsv,
            'exit_code' => $failureReason === null ? 0 : 1,
            'failure_reason' => $failureReason,
            'notification_error' => $notificationError,
            'elapsed_milliseconds' => $elapsedMilliseconds,
        ]);
    }

    public function deleteExpiredExecutions(): void
    {
        $this->connection->exec(
            'DELETE FROM etc_execution_log WHERE started_at < UTC_TIMESTAMP(6) - INTERVAL 90 DAY',
        );
    }
}
