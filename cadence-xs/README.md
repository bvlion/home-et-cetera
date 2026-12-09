# cadence-xs

メール処理・記念日通知・ETC利用明細通知を提供するXServer上の認証付きHTTP APIです。Slim 4とPDOを使用し、処理はリクエスト内で完了します。コマンドは`cadence-xs/`で実行します。 [本番実行環境](docs/production-environment.md) · [作業ルール](AGENTS.md)

## 環境設定

`.env.example`を参考に、サービスディレクトリの`.env`または実行環境の環境変数で設定します。実際の値は非公開で管理します。

| 環境変数 | 用途 |
| --- | --- |
| `APP_TIMEZONE` | アプリケーションのタイムゾーン |
| `DB_HOST`、`DB_PORT`、`DB_NAME`、`DB_USER`、`DB_PASSWORD` | MySQLの接続情報 |
| `IMAP_HOST`、`IMAP_PORT`、`IMAP_USERNAME`、`IMAP_PASSWORD` | IMAPの接続情報 |
| `SLACK_BOT_TOKEN` | Slack Bot Token |
| `SCHEDULER_BEARER_TOKEN` | 定期実行API用Bearer Token |
| `SLACK_TEST_CHANNEL_ID` | Slackの手動疎通確認用チャンネルID |

`SLACK_TEST_CHANNEL_ID`以外はアプリ共通の必須設定です。ETC通知には[ETC専用の環境変数](#etc専用の環境変数)も設定します。

### Slack App設定

1. cadence-xs専用のSlack Appに`chat:write`、`chat:write.customize`、`files:write`を設定します。スコープを変更した場合はAppを再インストールします。
2. Botをメール・記念日・ETCの各通知先へ招待し、`SLACK_BOT_TOKEN`にBot Tokenを設定します。通知先にはチャンネルIDを指定します。
3. Bot Tokenを更新するときは、旧Tokenを失効させてAppを再認可し、新しい値を設定して疎通確認を行います。3つの通知機能が共通のTokenを使用します。

テキスト通知では表示名とアイコンを指定できます。HTMLメールのPDF共有には`files:write`を使用します。Bot TokenとチャンネルIDは非公開で管理します。

## API

次の各ルートでは、`Authorization: Bearer <SCHEDULER_BEARER_TOKEN>`を送信します。認証情報がない場合や一致しない場合はHTTP 401を返します。

| ルート | 処理 |
| --- | --- |
| `POST /api/mail/process` | メールのSlack通知と振り分け |
| `POST /api/dating/notify` | 記念日通知 |
| `POST /api/etc/notify` | ETC利用明細通知 |

### メール処理API

`mail_api`でルールを管理します。`enable_flag = 1`のルールを登録順に処理し、INBOXの送信者または件名に`target_from`が大文字・小文字を区別せず部分一致したメールを対象とします。

| 列 | 用途 |
| --- | --- |
| `target_from` | 送信者または件名に含まれる文字列 |
| `to_folder` | 移動先フォルダ |
| `channel_id` | SlackチャンネルID。`NULL`は既読化と移動のみ |
| `user_name` | Slackの表示名 |
| `icon_url` | SlackのアイコンURL |
| `prefix_format` | 表示名の末尾に付加する受信日時の書式。`NULL`または空文字列は付加なし |
| `enable_flag` | ルールの有効状態 |

プレーンテキストのメールは件名と本文を投稿し、本文は先頭4,000文字までを使用します。HTML本文があるメールはHTMLからPDFを作成し、件名を添えて共有します。

`prefix_format`の対応記号は`y`（年）、`M`（月）、`d`（日）、`H`（24時間制の時）、`h`（12時間制の時）、`m`（分）、`s`（秒）です。記号1文字ではゼロ埋めせず、同じ記号を繰り返すとその文字数を最小桁数としてゼロ埋めします。`yy`は西暦の下2桁を表し、月は`M`と`MM`に対応します。書式の例は`yyyy/MM/dd HH:mm`です。

固定の英字は`'Received '`のように一重引用符で囲みます。ASCII英字と一重引用符以外の文字はそのまま出力されます。引用の外で`''`と書くと一重引用符1文字を出力します。日時を整形する際に未対応の記号や閉じていない引用符があると、そのメールは処理失敗になります。受信日時はIMAPの`INTERNALDATE`を日本時間で扱い、取得できない場合は`user_name`だけで表示します。

Slack投稿に成功してから、メールを既読にして移動します。Slack投稿後にメール処理が失敗した場合は、次回に既読化と移動だけを再試行します。完了済みの処理履歴は90日間保持します。投稿済みで移動未完了の履歴は完了まで保持します。件名や本文は処理履歴に保存しません。

PDFには同梱のIPAexゴシックを使用し、本文内のCID画像を埋め込みます。HTMLの上限は5,000,000バイトで、超過したメールは失敗として扱います。外部画像の取得は公開IPアドレスのHTTP(S)に限り、リダイレクトは最大3回で、各接続先を検証します。画像ごとの接続タイムアウトは3秒、取得全体は10秒です。取得対象はGIF・JPEG・PNG・WebPで、1枚2,000,000バイト、メール全体4,000,000バイトが上限です。取得できない画像があってもPDFの生成を継続します。

処理結果はHTTP 200のJSONで返します。失敗したメールがある場合は`success`が`false`となり、`failure_count`に件数を返します。定期実行側で同じリクエストのレスポンス本文を確認すると、`failure_details`から失敗箇所（`stage`）と理由（`reason`）ごとの`count`を確認できます。`count`の合計は`failure_count`と一致し、失敗がなければ`failure_details`は空配列になります。

```json
{
  "success": false,
  "failure_count": 3,
  "failure_details": [
    {"stage": "mail_read", "reason": "body_fetch_failed", "count": 1},
    {"stage": "slack_post", "reason": "channel_not_found", "count": 2}
  ]
}
```

| `stage` | 失敗箇所 |
| --- | --- |
| `history_read` | 処理履歴の取得 |
| `mail_read` | メールの取得・解析 |
| `slack_display_data`、`slack_display_name` | Slack表示設定の確認・表示名の整形 |
| `pdf_generation` | PDF生成 |
| `pdf_font_registration` | PDFの日本語フォント登録 |
| `pdf_html_load` | DompdfへのHTML読み込み |
| `pdf_render` | PDFの用紙設定・レンダリング |
| `pdf_output` | PDFバイナリの生成 |
| `slack_post` | Slackへのテキスト投稿 |
| `slack_upload_url`、`slack_file_upload`、`slack_file_share` | Slackのアップロード先取得・PDF送信・共有 |
| `history_record_slack_post` | Slack投稿済み履歴の保存 |
| `mail_mark_seen`、`mail_move` | メールの既読化・移動 |
| `history_mark_completed` | 完了履歴の保存 |

PDF変換で失敗した場合は、同じレスポンスの `failure_details` でPDFの各工程の `stage` と `reason` を確認します。たとえば `pdf_font_registration / font_registration_rejected` はDompdfがフォントを登録できずフォント一覧にも存在しない場合、`pdf_render / parent_table_missing` はセルや行の親テーブルが見つからない場合、`pdf_output / empty_output` は出力が空の場合です。既知の失敗に該当しない例外は `dompdf_exception` や `unexpected_throwable` などの固定コードで確認できます。

Slack APIが`channel_not_found`や`missing_scope`など許可リストにある理由コードを返すと、そのコードを確認できます。許可リストにないエラーには`api_request_failed`、HTTPエラーには理由コードがない場合に`http_429`などの固定形式、応答がない場合には`request_failed`を返します。診断情報に件名、本文、送信者、チャンネルID、認証情報、外部応答や例外の原文は含まれません。 [Slack投稿](https://docs.slack.dev/reference/methods/chat.postMessage/) · [アップロード先取得](https://docs.slack.dev/reference/methods/files.getUploadURLExternal/) · [ファイル共有](https://docs.slack.dev/reference/methods/files.completeUploadExternal/)

HTTP 500の場合は、該当時刻のPHPエラーログで`cadence-xs mail processing failed at`を検索します。その直後に`rule_read`（ルールの取得）、`mailbox_connect`（IMAP接続）、`mailbox_reference`（メールボックスの参照）、`mail_search`（メール一覧の取得）などの失敗箇所が記録されます。

画像の取得などに失敗してPDFの生成を継続した場合は、PHPエラーログの`pdf_image_failed`で理由コードを確認できます。

### 記念日通知

`dating`の`target_date`、`message`、`channel_id`で通知を設定します。`target_date`が`MMdd`の場合は毎年、`yyyyMMdd`の場合は指定日を初回として100日ごとに通知します。8桁の場合は`message`の`%s`に経過日数を挿入できます。`APP_TIMEZONE`の当日を基準に判定し、同じチャンネルの通知を1件にまとめます。正常終了時はHTTP 204を返します。

### ETC利用明細通知

定期実行はholidays-webhook-serverの時間トリガーから日本時間の毎時11分に`POST /api/etc/notify`を呼び出す構成です。Shift_JISのCSVは、所定の見出しと明細行の15列を検証します。空欄と引用符付き空文字は欠損として扱い、出口の日付と時刻は必須です。固定書式の明細を組み立て、Slack投稿とSHA-256の計算に使います。

通常実行と`--check`には、`etc_notification_history`に保存済みのハッシュが必要です。履歴が空か、最新ハッシュが小文字の16進数64桁でなければ、CSV取得前に処理が失敗します。

通常実行ではCSVを逆順に読み、最新ハッシュと一致する手前までを新着とします。一致する明細がなければ、取得範囲全体が通知対象です。新着があれば1件にまとめて投稿し、Slackの成功応答を確認してからハッシュと通知日時を保存します。Slackの受領が不明な場合や履歴の保存に失敗した場合は、次回に同じ明細が通知されることがあります。

通常実行でCSVの取得・解析、新着投稿、DB処理に失敗した場合は、設定済みのエラー通知先への投稿を試行します。APIは成功時にHTTP 200、失敗時にHTTP 500を返します。`failure_reason`は処理の失敗理由、`notification_error`はエラー通知自体の失敗理由です。

通常実行と確認モードの結果は`etc_execution_log`に記録します。項目はUTCの開始日時、CSV取得・解析の成否、終了コード、機密情報を除いた失敗理由、所要時間です。90日を過ぎた実行ログは次の実行時に削除し、ハッシュ履歴は保持します。

#### ETC専用の環境変数

| 環境変数 | 用途 |
| --- | --- |
| `ETC_USER_ID`、`ETC_PASSWORD` | ETC利用照会サービスの認証設定 |
| `ETC_SLACK_USERNAME` | Slackの表示名 |
| `ETC_SLACK_SUCCESS_CHANNEL_ID`、`ETC_SLACK_ERROR_CHANNEL_ID` | 新着・エラーの通知先チャンネルID |
| `ETC_SLACK_SUCCESS_ICON_URL`、`ETC_SLACK_ERROR_ICON_URL` | 新着・エラーのアイコンURL |
| `ETC_SLACK_SUCCESS_TEMPLATE` | 新着通知の書式。`{details}`を1回含める |
| `ETC_SLACK_ERROR_TEMPLATE` | エラー通知の書式。`{reason}`を1回含める |

## ローカル開発

Docker Composeを使用します。開発用プロジェクト名は`cadence-xs`です。初回は設定ファイルを用意し、依存関係とDBを準備して起動します。

```shell
cp .env.example .env
docker compose build app
docker compose run --rm app composer install
docker compose run --rm app composer migrate
docker compose up app
```

`http://127.0.0.1:8080`でAPIにアクセスできます。停止は`docker compose down`で行います。通常の停止やコンテナの再作成ではMySQL 5.7の`database` volumeを保持します。

開発用DBの全データを明示的に削除する場合だけ、`make db-wipe CONFIRM=yes`を使用します。再作成後は`composer migrate`を実行します。起動中の開発環境の再作成や削除、実環境への接続に関する許可は[作業ルール](AGENTS.md#docker運用の安全ルール)に従ってください。

### 検証

`make check`でComposerの検証・依存関係の導入、構文・規約の確認、マイグレーション、テストを行います。検証用プロジェクト`cadence-xs-check`では`.env.example`の架空値と専用volumeを使用し、ホストのポートを公開しません。通常は終了時に検証用リソースを削除します。異常終了後の手動削除は`make check-clean`で行います。

GitHub Actionsの`cadence-xs-test`も同じ`make check`を実行します。 [CI設定](../.github/workflows/cadence-xs-ci.yaml)

### データベースマイグレーション

SQLファイルは名前の昇順で適用し、適用済みのファイルを`schema_migrations`に保存します。追加のSQLは[マイグレーションのルール](database/migrations/README.md)に従ってください。本番で手動適用する場合は次を使います。

```shell
/usr/bin/php8.5 bin/migrate.php
```

## 本番デプロイ

GitHub Actionsは`cadence-xs-v*`タグのソースを取得し、`cadence-xs/`をSSH経由の`rsync`でXServerへ配備します。

### 初回構築

1. アカウントホーム配下の公開領域外に`<deploy-directory>/cadence-xs`を作成します。この配備先を`<app-directory>`と表記します。

    ```shell
    mkdir -p '<app-directory>'
    ```

2. 公開領域外の専用ツールディレクトリへComposer 2を配置します。公式手順でインストーラーのSHA-384を検証し、`php`の代わりに`/usr/bin/php8.5`を指定します。 [Composerの導入手順](https://getcomposer.org/download/)
3. `<app-directory>/.env`に本番設定を配置し、権限を600にします。`public_html/index.php`には`<app-directory>/public/index.php`へのシンボリックリンクを作成します。配備時に`.htaccess`を通常ファイルとしてコピーします。

    ```shell
    ln -s '<app-directory>/public/index.php' '<public_html-directory>/index.php'
    ```

4. XServerで`rsync --version`を確認します。専用のSSH鍵を作成して公開鍵をXServerに登録し、照合用のホスト鍵と以下のGitHub Secretsを設定します。
5. 新しい`cadence-xs-v*`タグをpushし、配備と未認証疎通確認の成功を確認します。

| GitHub Secret | 用途 |
| --- | --- |
| `DEPLOY_SSH_HOST`、`DEPLOY_SSH_PORT`、`DEPLOY_SSH_USER` | SSHのホスト、ポート、ユーザー |
| `DEPLOY_SSH_PRIVATE_KEY` | 配備専用のSSH秘密鍵 |
| `DEPLOY_SSH_KNOWN_HOSTS` | ホスト鍵照合用のknown_hosts |
| `DEPLOY_PATH` | `<deploy-directory>`の絶対パス |
| `DEPLOY_COMPOSER_PATH` | 専用`composer.phar`の絶対パス |
| `DEPLOY_PUBLIC_PATH` | `public_html`の絶対パス |
| `DEPLOY_BASE_URL` | 未認証疎通確認を行う本番URL |

### 通常更新

配備するcommitに新しいタグを付けてpushします。

```shell
git tag cadence-xs-v1.2.3
git push origin cadence-xs-v1.2.3
```

Actionsはタグのファイルを`<app-directory>`に同期し、タグに存在しない配備対象ファイルを削除します。`.env`、`.env.*`（`.env.example`を除く）、`vendor`、`composer.phar`、`database/dumps`、`.git`、PHPUnitのキャッシュを転送と削除の対象から除外します。独自の非公開設定や運用データは、配備ディレクトリの外で管理してください。

ファイルの配備後にXServerで`/usr/bin/php8.5`を使い、専用Composerで`composer.lock`の本番依存を導入してから、既存のDBへ未適用のマイグレーションを適用します。公開用`.htaccess`をコピーし、runnerから3つのAPIのHTTP 401を確認します。配備したタグとcommitはActionsのログに記録します。

### 切り戻し

過去に配備が成功したタグを確認し、GitHub Actionsの`cadence-xs Production Deploy`でRun workflowを選択します。ブランチは`main`、`release_tag`には戻す`cadence-xs-v*`タグを指定します。指定したタグで同期、Composer、マイグレーション、公開設定の反映、未認証疎通確認が実行されます。

適用済みのDB変更は保持されます。切り戻すアプリが現在のDBスキーマに対応していることを確認してください。DBの復旧が必要な場合はバックアップからの復元または追加マイグレーションを検討します。

### 疎通確認

未認証のルーティング確認は、次のコマンドで手動実行できます。メール処理、記念日通知、ETC通知のすべてがHTTP 401を返すことを確認します。

```shell
bin/check-deploy-connectivity.sh 'https://<domain>'
```

外部サービスの疎通確認は必要時に手動で実行します。Slackでは`SLACK_BOT_TOKEN`と`SLACK_TEST_CHANNEL_ID`を設定してテスト投稿します。IMAPでは環境設定表の4項目を使用し、INBOXを読み取り専用で確認します。ETCの`--check`はCSV取得・解析、最新の保存済みハッシュとの一致、設定を確認します。確認モードは実行ログに記録し、Slackへの投稿と通知成功履歴の更新を行いません。

```shell
/usr/bin/php8.5 bin/check-slack.php
/usr/bin/php8.5 bin/check-imap.php
/usr/bin/php8.5 bin/etc-notification.php --check
```

Dockerで外部サービスを確認する場合は、上記の`/usr/bin/php8.5`を`docker compose run --rm --no-deps app php`に置き換えます。

認証ヘッダーの転送を手動で確認する場合は、対象処理が通知やメール移動を起こさない状態で、正しいBearer Tokenを付与してAPIを呼び出します。該当する記念日がない場合はHTTP 204、有効なメール処理ルールがない場合はHTTP 200と`{"success":true,"failure_count":0,"failure_details":[]}`が返ります。

### 運用時の確認

- HTTPアクセスやPHPのエラーはXServerのアクセスログ・エラーログで確認します。ETCの実行結果は`etc_execution_log`で確認します。
- 保存したHTMLメールを確認用にPDFへ変換できます。実メールや生成物は非公開で管理します。

  ```shell
  /usr/bin/php8.5 bin/convert-html-to-pdf.php '<html-file>' '<pdf-file>'
  ```
