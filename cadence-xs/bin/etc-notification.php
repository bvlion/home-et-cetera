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

    $sourceRepository = realpath($argv[2]);
    if ($sourceRepository === false || !is_dir($sourceRepository)) {
        throw new UnexpectedValueException('移行元リポジトリのディレクトリを確認できませんでした。');
    }

    $git = 'git --no-pager -C ' . escapeshellarg($sourceRepository);
    exec(
        $git . " rev-parse --is-shallow-repository --verify 'refs/remotes/origin/main^{commit}' 2>/dev/null",
        $source,
        $status,
    );
    if ($status !== 0 || ($source[0] ?? '') !== 'false' || !preg_match('/\A[0-9a-f]{40}\z/', $source[1] ?? '')) {
        throw new UnexpectedValueException('移行元の完全なGit履歴と origin/main が必要です。');
    }

    $sourceHead = $source[1];
    exec(
        $git . " log --first-parent --reverse --format='%H %ct' $sourceHead -- before_hash.txt 2>/dev/null",
        $commits,
        $status,
    );
    if ($status !== 0) {
        throw new UnexpectedValueException('移行元のコミット履歴を読み取れませんでした。');
    }

    $history = [];
    foreach ($commits as $index => $commit) {
        if (!preg_match('/\A([0-9a-f]{40}) ([0-9]+)\z/', $commit, $metadata)) {
            throw new UnexpectedValueException('移行元のコミット日時を読み取れませんでした。');
        }

        [, $sourceCommit, $committedAt] = $metadata;
        $contents = [];
        exec($git . " show $sourceCommit:before_hash.txt 2>/dev/null", $contents, $status);
        if ($status !== 0) {
            throw new UnexpectedValueException('移行元のハッシュ履歴を読み取れませんでした。');
        }

        $hash = trim(implode("\n", $contents));
        if ($index === 0 && $hash === '') {
            continue;
        }
        if (!preg_match('/\A[0-9a-f]{64}\z/', $hash)) {
            throw new UnexpectedValueException('移行元のハッシュ履歴の書式が正しくありません。');
        }

        $history[] = [
            'usage_hash' => $hash,
            'notified_at' => gmdate('Y-m-d H:i:s.000000', (int) $committedAt),
            'source_commit' => $sourceCommit,
        ];
    }

    $latestEntry = end($history);
    $contents = [];
    exec($git . " show $sourceHead:before_hash.txt 2>/dev/null", $contents, $status);
    if ($status !== 0 || $latestEntry === false || $latestEntry['usage_hash'] !== trim(implode("\n", $contents))) {
        throw new UnexpectedValueException('履歴の末尾と移行元の最新ハッシュが一致しません。');
    }

    $connection = $etcConnectionFactory->create();
    $repository = new EtcNotificationRepository($connection);
    if (!$repository->lockNotificationHistory()) {
        throw new UnexpectedValueException('ETC通知はすでに実行中です。');
    }

    $importedHistory = $connection->query(
        'SELECT usage_hash, notified_at, source_commit FROM etc_notification_history '
            . 'WHERE source_commit IS NOT NULL ORDER BY id',
    )->fetchAll(PDO::FETCH_ASSOC);
    if ($importedHistory === []) {
        $existingHistory = $connection->query(
            'SELECT id, usage_hash, notified_at FROM etc_notification_history ORDER BY id LIMIT 2',
        )->fetchAll(PDO::FETCH_ASSOC);
        if (
            $existingHistory !== [] && (
                count($existingHistory) !== 1
                || $existingHistory[0]['notified_at'] !== null
                || $existingHistory[0]['usage_hash'] !== $latestEntry['usage_hash']
            )
        ) {
            throw new UnexpectedValueException('既存の通知履歴があるため、移行元の履歴を初期登録できません。');
        }

        $connection->beginTransaction();
        if ($existingHistory !== []) {
            $statement = $connection->prepare('DELETE FROM etc_notification_history WHERE id = :id');
            $statement->execute(['id' => $existingHistory[0]['id']]);
        }
        foreach ($history as $entry) {
            $repository->recordHash($entry['usage_hash'], $entry['notified_at'], $entry['source_commit']);
        }
        $connection->commit();
    } elseif ($importedHistory !== $history) {
        throw new UnexpectedValueException('登録済みの移行元履歴と内容が一致しません。');
    }

    fwrite(STDOUT, sprintf("移行元のハッシュ履歴 %d 件を確認しました。\n", count($history)));
} catch (UnexpectedValueException $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
} catch (Throwable) {
    fwrite(STDERR, "ETC通知の確認処理を完了できませんでした。\n");
    exit(1);
}
