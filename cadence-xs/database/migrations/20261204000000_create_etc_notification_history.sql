CREATE TABLE IF NOT EXISTS etc_notification_history (
    usage_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    notified_at DATETIME(6) NOT NULL,
    PRIMARY KEY (usage_hash)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
