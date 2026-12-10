<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

if ($argc !== 2 || $argv[1] !== '--check') {
    fwrite(STDERR, "使用方法: php bin/etc-notification.php --check\n");
    exit(1);
}

require_once __DIR__ . '/../vendor/autoload.php';
$logger = require __DIR__ . '/../bootstrap/logging.php';

try {
    $configuration = require __DIR__ . '/../bootstrap/config.php';
    $service = require __DIR__ . '/../bootstrap/etc-notification.php';

    $result = $service->run(shouldCheck: true);
    fwrite(
        $result['success'] ? STDOUT : STDERR,
        json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n",
    );
    exit($result['success'] ? 0 : 1);
} catch (Throwable $exception) {
    $logger->error('ETC通知の確認処理を完了できませんでした。', ['exception' => $exception]);
    exit(1);
}
