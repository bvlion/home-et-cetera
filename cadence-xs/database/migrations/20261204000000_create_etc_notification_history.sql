CREATE TABLE IF NOT EXISTS etc_notification_history (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    usage_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    notified_at DATETIME(6) NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS etc_execution_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    started_at DATETIME(6) NOT NULL,
    is_check TINYINT UNSIGNED NOT NULL,
    is_csv_acquired TINYINT UNSIGNED NOT NULL DEFAULT 0,
    exit_code TINYINT UNSIGNED NULL,
    failure_reason VARCHAR(512) NULL,
    notification_error VARCHAR(512) NULL,
    elapsed_milliseconds INT UNSIGNED NULL,
    PRIMARY KEY (id),
    KEY execution_log_retention (started_at)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
