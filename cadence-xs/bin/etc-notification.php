<?php

declare(strict_types=1);

use Bvlion\CadenceXs\Etc\EtcNotificationRepository;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$isCheck = $argc === 2 && $argv[1] === '--check';
$isImport = $argc === 3 && $argv[1] === '--import-hash';
if (!$isCheck && !$isImport) {
    fwrite(STDERR, "使用方法: php bin/etc-notification.php --check | --import-hash <before_hash.txt>\n");
    exit(1);
}

require_once __DIR__ . '/../vendor/autoload.php';

try {
    $configuration = require __DIR__ . '/../bootstrap/config.php';
    $service = require __DIR__ . '/../bootstrap/etc-notification.php';

    if ($isCheck) {
        $result = $service->run(shouldCheck: true);
        fwrite(
            $result['success'] ? STDOUT : STDERR,
            json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n",
        );
        exit($result['success'] ? 0 : 1);
    }

    $contents = is_file($argv[2]) ? @file_get_contents($argv[2], false, null, 0, 256) : false;
    $hash = is_string($contents) && strlen($contents) < 256 ? trim($contents) : '';
    if (preg_match('/\A[0-9a-f]{64}\z/', $hash) !== 1) {
        fwrite(STDERR, "移行元のハッシュファイルを読み取れないか、書式が正しくありません。\n");
        exit(1);
    }

    $repository = new EtcNotificationRepository($etcConnectionFactory->create());
    if (!$repository->lockNotificationHistory()) {
        fwrite(STDERR, "ETC通知はすでに実行中です。\n");
        exit(1);
    }

    $latestHash = $repository->findLatestHash();
    if ($latestHash !== null && $latestHash !== $hash) {
        fwrite(STDERR, "異なるハッシュがすでに登録されています。\n");
        exit(1);
    }
    if ($latestHash === null) {
        $repository->recordHash($hash, isImported: true);
    }

    fwrite(STDOUT, "移行元のハッシュを確認しました。\n");
} catch (Throwable) {
    fwrite(STDERR, "ETC通知の確認処理を完了できませんでした。\n");
    exit(1);
}
