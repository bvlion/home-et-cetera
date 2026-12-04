<?php

declare(strict_types=1);

namespace Bvlion\CadenceXs\Etc;

use PDO;

final class EtcNotificationRepository
{
    public function __construct(private PDO $connection)
    {
    }

    public function lockNotificationHistory(): bool
    {
        // The nonpersistent PDO connection holds the MySQL lock until it closes.
        return (int) $this->connection->query(
            "SELECT GET_LOCK(CONCAT('cadence-xs:etc:', SHA1(DATABASE())), 0)",
        )->fetchColumn() === 1;
    }

    public function findLatestHash(): ?string
    {
        $hash = $this->connection->query(
            'SELECT usage_hash FROM etc_notification_history ORDER BY id DESC LIMIT 1',
        )->fetchColumn();

        return $hash === false ? null : $hash;
    }

    public function recordHash(string $hash, ?string $notifiedAt = null, ?string $sourceCommit = null): void
    {
        $statement = $this->connection->prepare(
            <<<'SQL'
                INSERT INTO etc_notification_history (usage_hash, notified_at, source_commit)
                VALUES (:usage_hash, COALESCE(:notified_at, UTC_TIMESTAMP(6)), :source_commit)
                SQL,
        );
        $statement->execute([
            'usage_hash' => $hash,
            'notified_at' => $notifiedAt,
            'source_commit' => $sourceCommit,
        ]);
    }

    public function startExecution(bool $shouldCheck): int
    {
        $statement = $this->connection->prepare(
            <<<'SQL'
                INSERT INTO etc_execution_log (started_at, is_check)
                VALUES (UTC_TIMESTAMP(6), :is_check)
                SQL,
        );
        $statement->execute(['is_check' => (int) $shouldCheck]);

        return (int) $this->connection->lastInsertId();
    }

    public function finishExecution(
        int $executionId,
        bool $hasAcquiredCsv,
        ?string $failureReason,
        ?string $notificationError,
        int $elapsedMilliseconds,
    ): void {
        $statement = $this->connection->prepare(
            <<<'SQL'
                UPDATE etc_execution_log
                SET is_csv_acquired = :is_csv_acquired,
                    exit_code = :exit_code,
                    failure_reason = :failure_reason,
                    notification_error = :notification_error,
                    elapsed_milliseconds = :elapsed_milliseconds
                WHERE id = :id
                SQL,
        );
        $statement->execute([
            'is_csv_acquired' => (int) $hasAcquiredCsv,
            'exit_code' => $failureReason === null ? 0 : 1,
            'failure_reason' => $failureReason,
            'notification_error' => $notificationError,
            'elapsed_milliseconds' => $elapsedMilliseconds,
            'id' => $executionId,
        ]);
    }

    public function deleteExpiredExecutions(): void
    {
        $this->connection->exec(
            'DELETE FROM etc_execution_log WHERE started_at < UTC_TIMESTAMP(6) - INTERVAL 90 DAY',
        );
    }
}
