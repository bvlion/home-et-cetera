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
        try {
            $repository = new EtcNotificationRepository($this->connectionFactory->create());
        } catch (Throwable) {
            return [
                'success' => false,
                'failure_reason' => 'データベースに接続できませんでした。',
                'notification_error' => null,
            ];
        }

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

        $stage = 'execution_log';
        try {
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
            $detailTemplate = $this->settings['ETC_DETAIL_TEMPLATE'];
            if (
                substr_count($detailTemplate, '{entry}') !== 1
                || substr_count($detailTemplate, '{exit}') !== 1
                || substr_count($detailTemplate, '{amount}') !== 1
            ) {
                throw new UnexpectedValueException('明細の通知書式を確認できませんでした。');
            }
            $difference = EtcUsageDetails::difference($rows, $beforeHash, $detailTemplate);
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
                'execution_log' => '期限切れの実行ログを削除できませんでした。',
                'history_read' => '利用明細ハッシュを読み込めませんでした。',
                'slack' => 'Slack通知の成功を確認できませんでした。',
                'history_write' => 'Slack通知後に利用明細ハッシュを保存できませんでした。',
                default => $stage . ' 予期しないエラーが発生しました。',
            };
        }

        if (
            !$shouldCheck
            && $failureReason !== null
            && in_array($stage, ['history_read', 'ETC', 'csv_parse', 'difference', 'history_write'], true)
        ) {
            try {
                if ($isErrorNotificationConfigured) {
                    $this->slackClient->postCustomMessage(
                        $this->settings['ETC_SLACK_ERROR_CHANNEL_ID'],
                        strtr($this->settings['ETC_SLACK_ERROR_TEMPLATE'], ['{reason}' => $failureReason]),
                        $this->settings['ETC_SLACK_USERNAME'],
                        $this->settings['ETC_SLACK_ERROR_ICON_URL'],
                    );
                } else {
                    $notificationError = 'Slackエラー通知の設定を確認できませんでした。';
                }
            } catch (Throwable) {
                $notificationError = 'Slackエラー通知の成功を確認できませんでした。';
            }
        }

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
            $failureReason ??= '実行ログを完了できませんでした。';
        }

        return [
            'success' => $failureReason === null,
            'failure_reason' => $failureReason,
            'notification_error' => $notificationError,
        ];
    }
}
