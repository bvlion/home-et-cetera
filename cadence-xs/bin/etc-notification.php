<?php

declare(strict_types=1);

use Bvlion\CadenceXs\Etc\EtcNotificationRepository;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$isCheck = $argc === 2 && $argv[1] === '--check';
$isImport = $argc === 3 && $argv[1] === '--import-history';
if (!$isCheck && !$isImport) {
    fwrite(STDERR, "使用方法: php bin/etc-notification.php --check | --import-history <移行元リポジトリ>\n");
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

    $git = 'git --no-pager -C ' . escapeshellarg($argv[2]);
    if (exec($git . ' rev-parse --is-shallow-repository 2>/dev/null') !== 'false') {
        throw new UnexpectedValueException('移行元の完全なGit履歴が必要です。');
    }

    exec(
        $git . " log --first-parent --reverse --format='%H %ct'"
            . ' refs/remotes/origin/main -- before_hash.txt 2>/dev/null',
        $commits,
        $status,
    );
    if ($status !== 0 || $commits === []) {
        throw new UnexpectedValueException('移行元の origin/main からハッシュ履歴を読み取れませんでした。');
    }

    $connection = $etcConnectionFactory->create();
    $repository = new EtcNotificationRepository($connection);
    $latestHash = null;

    $connection->beginTransaction();
    foreach ($commits as $index => $commit) {
        [$revision, $committedAt] = explode(' ', $commit);
        $contents = [];
        exec($git . ' show ' . escapeshellarg($revision . ':before_hash.txt') . ' 2>/dev/null', $contents, $status);
        $hash = trim(implode("\n", $contents));
        if ($status === 0 && $index === 0 && $hash === '') {
            continue;
        }
        if ($status !== 0 || !preg_match('/\A[0-9a-f]{64}\z/', $hash)) {
            throw new UnexpectedValueException('移行元のハッシュ履歴が読み取れないか、書式が正しくありません。');
        }

        $repository->recordHash($hash, gmdate('Y-m-d H:i:s', (int) $committedAt));
        $latestHash = $hash;
    }
    if ($latestHash === null || $repository->findLatestHash() !== $latestHash) {
        throw new UnexpectedValueException('取込後の最新ハッシュが移行元と一致しません。');
    }
    $connection->commit();

    fwrite(STDOUT, "移行元のハッシュ履歴を取り込みました。\n");
} catch (UnexpectedValueException $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
} catch (Throwable) {
    fwrite(STDERR, "ETC通知の確認処理を完了できませんでした。\n");
    exit(1);
}
