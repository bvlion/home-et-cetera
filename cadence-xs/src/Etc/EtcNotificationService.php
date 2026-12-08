<?php

declare(strict_types=1);

namespace Bvlion\CadenceXs\Etc;

use Bvlion\CadenceXs\Database\ConnectionFactory;
use Bvlion\CadenceXs\Slack\SlackClient;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;
use UnexpectedValueException;

final class EtcNotificationService
{
    /** @param array<string, string> $settings */
    public function __construct(
        private ConnectionFactory $connectionFactory,
        private EtcCsvClient $csvClient,
        private SlackClient $slackClient,
        private array $settings,
    ) {
    }

    /** @return array{success: bool, failure_reason: ?string, notification_error: ?string} */
    public function run(bool $shouldCheck = false): array
    {
        $startedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $startedNanoseconds = hrtime(true);
        $repository = null;
        $failureReason = null;
        $notificationError = null;
        $hasAcquiredCsv = false;
        $hasSlackUsername = $this->settings['ETC_SLACK_USERNAME'] !== '';
        $isSuccessNotificationConfigured = $hasSlackUsername
            && $this->settings['ETC_SLACK_SUCCESS_CHANNEL_ID'] !== ''
            && $this->settings['ETC_SLACK_SUCCESS_ICON_URL'] !== ''
            && substr_count($this->settings['ETC_SLACK_SUCCESS_TEMPLATE'], '{details}') === 1;
        $isErrorNotificationConfigured = $hasSlackUsername
            && $this->settings['ETC_SLACK_ERROR_CHANNEL_ID'] !== ''
            && $this->settings['ETC_SLACK_ERROR_ICON_URL'] !== ''
            && substr_count($this->settings['ETC_SLACK_ERROR_TEMPLATE'], '{reason}') === 1;

        $stage = 'database_connection';
        try {
            $repository = new EtcNotificationRepository($this->connectionFactory->create());

            $stage = 'execution_log';
            $repository->deleteExpiredExecutions();

            $stage = 'history_read';
            $beforeHash = $repository->findLatestHash();
            if ($beforeHash === null) {
                throw new UnexpectedValueException('移行元の利用明細ハッシュが登録されていません。');
            }

            if (preg_match('/\A[0-9a-f]{64}\z/', $beforeHash) !== 1) {
                throw new UnexpectedValueException('保存済みの利用明細ハッシュの書式が正しくありません。');
            }

            $stage = 'ETC';
            $userId = $this->settings['ETC_USER_ID'];
            $password = $this->settings['ETC_PASSWORD'];
            if ($userId === '' || $password === '') {
                throw new UnexpectedValueException('認証設定が見つかりません。');
            }
            $csv = $this->csvClient->download($userId, $password);

            $stage = 'csv_parse';
            $rows = EtcUsageDetails::parse($csv);
            $hasAcquiredCsv = true;

            $stage = 'difference';
            $difference = EtcUsageDetails::difference($rows, $beforeHash);
            if ($shouldCheck && !$difference['hasStateMatch']) {
                throw new UnexpectedValueException('取得範囲に保存済みハッシュと一致する明細がありません。');
            }

            if ($shouldCheck || $difference['latestHash'] !== null) {
                $stage = 'slack';
                if (!$isSuccessNotificationConfigured || ($shouldCheck && !$isErrorNotificationConfigured)) {
                    throw new UnexpectedValueException('Slack通知の設定を確認できませんでした。');
                }
                if (!$shouldCheck) {
                    $this->slackClient->postCustomMessage(
                        $this->settings['ETC_SLACK_SUCCESS_CHANNEL_ID'],
                        strtr($this->settings['ETC_SLACK_SUCCESS_TEMPLATE'], ['{details}' => $difference['details']]),
                        $this->settings['ETC_SLACK_USERNAME'],
                        $this->settings['ETC_SLACK_SUCCESS_ICON_URL'],
                    );

                    $stage = 'history_write';
                    $repository->recordHash($difference['latestHash']);
                }
            }
        } catch (UnexpectedValueException $exception) {
            $failureReason = $stage . ' ' . $exception->getMessage();
        } catch (Throwable) {
            $failureReason = match ($stage) {
                'database_connection' => 'データベースに接続できませんでした。',
                'execution_log' => '期限切れの実行ログを削除できませんでした。',
                'history_read' => '利用明細ハッシュを読み込めませんでした。',
                'slack' => 'Slack通知の成功を確認できませんでした。',
                'history_write' => 'Slack通知後に利用明細ハッシュを保存できませんでした。',
                default => $stage . ' 予期しないエラーが発生しました。',
            };
        }

        if (!$shouldCheck && $failureReason !== null) {
            if ($isErrorNotificationConfigured) {
                try {
                    $this->slackClient->postCustomMessage(
                        $this->settings['ETC_SLACK_ERROR_CHANNEL_ID'],
                        strtr($this->settings['ETC_SLACK_ERROR_TEMPLATE'], ['{reason}' => $failureReason]),
                        $this->settings['ETC_SLACK_USERNAME'],
                        $this->settings['ETC_SLACK_ERROR_ICON_URL'],
                    );
                } catch (Throwable) {
                    $notificationError = 'Slackエラー通知の成功を確認できませんでした。';
                }
            } else {
                $notificationError = 'Slackエラー通知の設定を確認できませんでした。';
            }
        }

        $logFailureReason = null;
        if ($repository !== null) {
            try {
                $repository->recordExecution(
                    $startedAt,
                    $shouldCheck,
                    $hasAcquiredCsv,
                    $failureReason,
                    $notificationError,
                    intdiv(hrtime(true) - $startedNanoseconds, 1_000_000),
                );
            } catch (Throwable) {
                $logFailureReason = '実行ログを完了できませんでした。';
                $failureReason ??= $logFailureReason;
            }
        }

        if (!$shouldCheck && $logFailureReason !== null) {
            if ($isErrorNotificationConfigured) {
                try {
                    $this->slackClient->postCustomMessage(
                        $this->settings['ETC_SLACK_ERROR_CHANNEL_ID'],
                        strtr($this->settings['ETC_SLACK_ERROR_TEMPLATE'], ['{reason}' => $logFailureReason]),
                        $this->settings['ETC_SLACK_USERNAME'],
                        $this->settings['ETC_SLACK_ERROR_ICON_URL'],
                    );
                } catch (Throwable) {
                    $notificationError = 'Slackエラー通知の成功を確認できませんでした。';
                }
            } else {
                $notificationError = 'Slackエラー通知の設定を確認できませんでした。';
            }
        }

        return [
            'success' => $failureReason === null,
            'failure_reason' => $failureReason,
            'notification_error' => $notificationError,
        ];
    }
}
