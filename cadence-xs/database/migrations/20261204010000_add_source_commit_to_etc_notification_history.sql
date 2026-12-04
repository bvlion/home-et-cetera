ALTER TABLE etc_notification_history
    ADD COLUMN source_commit CHAR(40) CHARACTER SET ascii COLLATE ascii_bin NULL,
    ADD UNIQUE KEY etc_notification_source_commit (source_commit);
