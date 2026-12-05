# cadence-xs

この文書はcadence-xs専用の機能・開発・運用手順です。コマンドとファイルパスは、特記がない限り`cadence-xs/`を基準とします。リポジトリ全体の目的と構成は[ルートREADME](../README.md)を参照してください。

cadence-xsは、XServer上で動作する認証付きHTTP APIを提供するプロジェクトです。

旧サービス名はBvlionBatch5です。PHPの名前空間は`Bvlion\CadenceXs`です。

リポジトリルートから作業する場合は、最初に`cd cadence-xs`でサービスディレクトリへ移動してください。Git操作と`.github/`の設定はリポジトリ全体を対象とします。

## 提供する機能

- メールの取得・Slack通知・振り分け
- 記念日通知
- ETC利用明細のSlack通知

## 技術方針

- WebアプリケーションフレームワークにはSlim 4を使用します。
- データベースアクセスにはPDOを使用します。
- APIはHTTPリクエスト内で処理を完了する同期処理とします。
- `/health`エンドポイントは実装しません。
- 不要な抽象化、DIコンテナ、基底Repository、過剰なClean Architectureは導入しません。

本番実行環境と配置構成は[本番実行環境](docs/production-environment.md)を参照してください。

## 環境設定

`.env.example`を`.env`としてコピーし、実行環境に合わせて値を設定します。

```shell
cp .env.example .env
```

| 環境変数 | 用途 |
| --- | --- |
| `APP_TIMEZONE` | アプリケーションのタイムゾーン |
| `DB_HOST` | データベースのホスト |
| `DB_PORT` | データベースのポート |
| `DB_NAME` | データベース名 |
| `DB_USER` | データベースのユーザー名 |
| `DB_PASSWORD` | データベースのパスワード |
| `SLACK_BOT_TOKEN` | Slack Bot Token |
| `SLACK_TEST_CHANNEL_ID` | Slack疎通確認時に使用するチャンネルID |
| `IMAP_HOST` | IMAPサーバーのホスト |
| `IMAP_PORT` | IMAPサーバーのポート |
| `IMAP_USERNAME` | IMAP接続のユーザー名 |
| `IMAP_PASSWORD` | IMAP接続のパスワード |
| `SCHEDULER_BEARER_TOKEN` | 定期実行API用Bearer Token |

`SLACK_TEST_CHANNEL_ID`を除く環境変数は、アプリ本体の動作に必須です。ETC通知で追加する設定は[ETC利用明細通知](#etc利用明細通知)を参照してください。本番値は`.env`または実行環境の環境変数で注入し、コミットしません。設定が未指定または空の場合は、秘密値を含めず、該当する環境変数名を示してリクエスト処理を失敗させます。`SLACK_TEST_CHANNEL_ID`はアプリ本体では使用せず、後述の「実チャンネルへの疎通確認」でのみ使用します。

## データベースとマイグレーション

ローカル開発ではMySQL 5.7コンテナを使用します。データベースを起動し、未適用のマイグレーションを適用します。

```shell
docker compose up --detach database
docker compose run --rm app composer migrate
```

マイグレーションSQLは`database/migrations`へ`YYYYMMDDHHMMSS_description.sql`形式で配置します。ファイル名の昇順で適用し、適用済みファイル名を`schema_migrations`テーブルへ記録するため、同じコマンドを再実行できます。

本番環境では、環境変数と依存関係を設定した後、XServerのPHP 8.5.5を明示して適用します。

```shell
/opt/php-8.5.5/bin/php bin/migrate.php
```

本番データ、データベースダンプ、個人情報、秘密情報はリポジトリへ配置しません。`dating`、`mail_api`、設定、メール処理履歴の各テーブルは、対応する後続Issueでマイグレーションを追加します。

## Slack App設定

cadence-xs専用のSlack App・Botを1つだけ使用します。メール・記念日・ETC利用明細の通知は、同一の`SLACK_BOT_TOKEN`で投稿します。機能ごとに別のApp・Bot・Tokenは作成しません。

本番Slack Appは、次の手順で設定します。

1. Slack Appの「Basic Information」で、Botの表示名とアイコンを設定します。
2. 「OAuth & Permissions」のBot Token Scopesへ`chat:write`・`chat:write.customize`・`files:write`を追加します。`chat:write.public`は追加しません(投稿先チャンネルへは、後述のとおりBotを明示的に招待して参加させるため不要です)。`files:write`は、HTML本文を持つメールをPDF化してSlackへ添付するために使用します(詳細は[メール処理API](#メール処理api)を参照)。
3. Slack Appを対象のワークスペースへインストール、またはScope変更後は再インストールします。Bot Token ScopeはSlack Appの認可情報に紐づくため、`chat:write.customize`や`files:write`をSlack App設定へ追加しただけでは既存のBot Tokenへ反映されません。「OAuth & Permissions」画面で再インストール(reinstall)を実行してScopeを反映させてください。再インストールしても既存のBot Tokenが必ず新しい値に変わるとは限らないため、実行後に「OAuth & Permissions」画面で現在のBot Tokenを確認し、本番環境の`SLACK_BOT_TOKEN`と一致しているか確認してください(一致していない場合のみ差し替えます)。
4. 通知先とする各チャンネルへSlack Appを招待し、参加させます(`chat:write.public`を使わないため、Botが参加していないチャンネルへは投稿できません)。
5. Bot Tokenを本番環境の`SLACK_BOT_TOKEN`へ設定します。
6. 通知先はチャンネルIDで管理し、実際のチャンネル名、チャンネルID、Bot Tokenをリポジトリや共有ログへ記録しません。

通常投稿にはSlack Web APIの[`chat.postMessage`](https://docs.slack.dev/reference/methods/chat.postMessage)を、HTMLメールのPDF投稿には[`files.getUploadURLExternal`](https://docs.slack.dev/reference/methods/files.getUploadURLExternal)・[`files.completeUploadExternal`](https://docs.slack.dev/reference/methods/files.completeUploadExternal)を使用します。

- datingは、`channel`と`text`だけを指定する通常投稿です。表示名・アイコンはリクエストで上書きせず、Botそのものの表示名・アイコンで投稿されます。
- mailのプレーンテキスト投稿は、`channel`・`text`に加えて`username`・`icon_url`を指定するカスタム投稿です。旧BvlionBatch4のメール転送元表示(送信元ごとの表示名・アイコン)を復元するため、`chat:write.customize`スコープを使ってメールルールごとに投稿の表示名とアイコンを上書きします。このカスタム表示は、家族内で利用する閉じたワークスペースにおけるメール転送元の識別が目的であり、人間へのなりすましを意図したものではありません。
- mailのPDF投稿(HTML本文を持つメール)も、同じ`channel_id`・`username`・`icon_url`を`files.completeUploadExternal`へ指定し、プレーンテキスト投稿と同じ表示名・アイコンでファイルを共有します。詳細は[メール処理API](#メール処理api)を参照してください。

### Bot Token漏洩時のローテーション

Bot Tokenが漏洩した、または漏洩した疑いがある場合は、次の手順でcadence-xs専用Bot単位にローテーションします。実際のTokenやチャンネルIDはいかなる記録にも残しません。

1. Slack Appの管理画面で、cadence-xs用Bot Tokenを失効させます。
2. cadence-xs用Slack Appを再認可し、新しいBot Tokenを発行します。
3. 本番環境の`SLACK_BOT_TOKEN`を新しいTokenへ差し替えます(全通知が同じ環境変数を参照しているため、差し替えは1箇所で完了します)。
4. 通知先とする各チャンネルへ、cadence-xs用Slack App・Botが参加した状態のままであることを確認します(`chat:write.public`を使わない構成のため、参加していないチャンネルには投稿できません)。
5. `bin/check-slack.php`でSlackへの疎通を確認します(「実チャンネルへの疎通確認」節を参照)。

実チャンネルへの疎通確認には`SLACK_BOT_TOKEN`と`SLACK_TEST_CHANNEL_ID`だけを使用します。DB、IMAP、Bearer Tokenなど、アプリ本体の他の環境変数は不要です。

ローカルでは、Git管理対象外の`.env`へ2つの値だけを設定し、Docker経由で実行します。次の値は実データから生成していない架空値のため、実行時は実際のBot Tokenと確認先チャンネルIDへ置き換えます。

```dotenv
SLACK_BOT_TOKEN=xoxb-example-bot-token
SLACK_TEST_CHANNEL_ID=C0000000000
```

```shell
docker compose run --rm --no-deps app php bin/check-slack.php
```

本番環境では、`.env`または実行環境へ同じ2つの環境変数を設定し、XServerのPHP 8.5.5を明示して実行します。

```shell
/opt/php-8.5.5/bin/php bin/check-slack.php
```

このコマンドはテスト用文面`Slack API connectivity test.`を1件投稿します。成功時はToken、チャンネルID、メッセージの`ts`を出力せず、`Slack connectivity check succeeded.`だけを表示します。

## 記念日通知

`dating`テーブルで通知日、通知文面、投稿先チャンネルIDを管理します。マイグレーションには本番値を含めません。通知設定には次の列を使用します。

| 列 | 用途 |
| --- | --- |
| `target_date` | 毎年通知する`MMdd`、または100日単位で通知する`yyyyMMdd` |
| `message` | 通知文面。`yyyyMMdd`の場合は`%s`へ経過日数を挿入 |
| `channel_id` | 投稿先のSlackチャンネルID |

`POST /api/dating/notify`は、日本時間の当日を基準に該当データを判定します。8桁の`yyyyMMdd`が未来の日付の場合は通知対象外です。同じチャンネルに複数の該当データがある場合は、文面を改行でまとめて1件投稿します。該当データがない場合は投稿しません。処理はリクエスト内で同期実行し、正常終了時はHTTP 204を返します。

## ETC利用明細通知

`POST /api/etc/notify` は `SCHEDULER_BEARER_TOKEN` で認証し、ETC利用照会サービスから取得したCSVを検証します。従来の明細順とSHA-256による差分判定を引き継ぎ、新着明細を1件のSlack投稿にまとめます。Slackの成功応答を確認した後に、新しいハッシュと通知日時を `etc_notification_history` に保存します。同じハッシュを再度通知した場合は、最新の通知日時を保持します。取得範囲に保存済みハッシュが見つからない場合は従来どおり取得範囲全体が通知対象です。初回の実行には移行元のハッシュ履歴の取込が必要です。

結果はJSONで返します。成功時はHTTP 200で `success` が `true` です。処理の失敗はHTTP 500で返し、安全な失敗理由を `failure_reason` に含めます。取得・解析の失敗や、Slack通知成功後にハッシュをDBへ保存できなかった場合は、既存のエラー通知先へ通知します。そのエラー通知も失敗した場合は `notification_error` に理由を返します。Slackの受領を確認できなかった場合や受領後にハッシュの保存が失敗した場合は、次回に同じ明細が通知される可能性があります。

### ETC専用の環境変数

| 環境変数 | 用途 |
| --- | --- |
| `ETC_USER_ID`、`ETC_PASSWORD` | ETC利用照会サービスの認証設定 |
| `ETC_SLACK_USERNAME` | 従来の通知の表示名 |
| `ETC_SLACK_SUCCESS_CHANNEL_ID`、`ETC_SLACK_ERROR_CHANNEL_ID` | 従来の新着・エラー通知先のチャンネルID |
| `ETC_SLACK_SUCCESS_ICON_URL`、`ETC_SLACK_ERROR_ICON_URL` | 従来の新着・エラー通知のアイコンURL |
| `ETC_DETAIL_TEMPLATE` | 従来の明細1件分の表示書式。`{entry}`、`{exit}`、`{amount}` を各1回含める |
| `ETC_SLACK_SUCCESS_TEMPLATE` | 従来の新着通知文面。明細一覧が入る位置に `{details}` を1回含める |
| `ETC_SLACK_ERROR_TEMPLATE` | 従来のエラー通知文面。失敗理由が入る位置に `{reason}` を1回含める |

本番値は既存の非公開 `.env` に設定します。移行元の通知文面から、明細の日付・時刻・場所を含む入場と退出の値、整形済みの料金、明細全体、エラー理由を該当する置換項目に差し替えます。明細の表示書式は、ラベル・空白・末尾の改行まで従来と一致させてください。SHA-256はその書式に実際の値を反映した各明細から計算します。`.env` では二重引用符内の `\n` で改行を指定できます。`.env.example` の文面は架空の値です。

### 本番切り替え

1. 既存のcadence-xsデプロイ手順で配備し、マイグレーションの適用を確認します。ETC設定を投入し、既存Botを従来の新着・エラー通知先へ招待します。
2. 旧GitHub Actionsの取得経路と、稼働中の旧ETC用Cronがあれば停止します。進行中の取得が完了したことを確認し、最後のSlack通知と照合したうえで、旧リポジトリの全履歴を公開領域と作業ツリーの外に取得します。履歴を省略するオプションは使いません。すでに全履歴をclone済みの場合は、移行元のディレクトリで `git fetch origin` を実行し、`origin/main` を最新にしてください。

   ```shell
   git clone --no-checkout https://github.com/bvlion/etc-use-service-scraping.git /path/to/etc-use-service-scraping
   ```

3. 切り替え時に一度だけ、旧 `main` の `before_hash.txt` の更新から、ハッシュとコミッター日時（UTC）を抜き出します。次のコマンドは初期の空ファイルを除き、SQLの値の一覧を非公開の作業ディレクトリに保存します。抽出が正常に終わり、値が出力されたことを確認してから投入に進みます。

   ```shell
   (
       set -euo pipefail
       umask 077
       cd /path/to/etc-use-service-scraping
       git log --first-parent --format='%H %ct' refs/remotes/origin/main -- before_hash.txt |
           while read -r commit committed_at; do
               usage_hash=$(git show "$commit:before_hash.txt")
               [ -n "$usage_hash" ] || continue
               [[ "$usage_hash" =~ ^[0-9a-f]{64}$ ]]
               notified_at=$(date -u -d "@$committed_at" '+%Y-%m-%d %H:%M:%S')
               printf "('%s', '%s'),\n" "$usage_hash" "$notified_at"
           done |
           sed '$s/,$//' > /path/to/private/etc-history-values.txt
   )
   ```

4. cadence-xsの既存DBに接続し、次の `<抽出した値の一覧>` を手順3のファイルの内容に置き換えて、`INSERT` 文を一度だけ手動で実行します。同じハッシュは最新日時の1行にまとめます。投入に失敗した場合は同じSQLを再実行できます。

   ```sql
   INSERT INTO etc_notification_history (usage_hash, notified_at)
   VALUES
   <抽出した値の一覧>
   ON DUPLICATE KEY UPDATE notified_at = GREATEST(notified_at, VALUES(notified_at));
   ```

   次のSQLで得たハッシュを、移行元で `git show refs/remotes/origin/main:before_hash.txt` を実行した結果と照合します。一致したハッシュから差分判定を継続します。抽出したファイルは公開領域や作業ツリーに置かず、照合後に削除します。

   ```sql
   SELECT usage_hash FROM etc_notification_history ORDER BY notified_at DESC LIMIT 1;
   ```

5. cadence-xsのディレクトリで `--check` を実行し、CSVの取得・解析、保存済みハッシュとの一致、Slack設定項目を確認します。

   ```shell
   /opt/php-8.5.5/bin/php bin/etc-notification.php --check
   ```

6. 確認が成功したら、holidays-webhook-serverの既存の時間トリガーから、日本時間の毎時11分にBearer Token付きの `POST /api/etc/notify` を呼び出すよう設定します。ETC専用Cronは登録しません。
7. 最初に新着が届いた際に、通知先・表示名・アイコン・文面とDBの履歴追加を照合します。`--check` はSlackに送信せず、通知成功時のハッシュ履歴も更新しないため、Botのチャンネル参加や投稿権限はこの本番確認に含めます。切り替え完了後に旧リポジトリへ移行先を案内し、Ruby版を公開アーカイブにします。

通常実行と確認モードは完了時に1件の実行ログを記録します。`etc_execution_log` にはUTCの開始日時、CSV取得・解析の成否、終了コード、安全な失敗理由、所要時間を記録します。90日を過ぎた実行ログは次の実行時に自動削除します。認証情報・セッション情報・明細は記録しません。移行元のハッシュ履歴と通知成功履歴は削除対象外です。

## API認証

認証対象ルートと使用するBearer Tokenは次のとおりです。

| ルート | 環境変数 |
| --- | --- |
| `POST /api/mail/process` | `SCHEDULER_BEARER_TOKEN` |
| `POST /api/dating/notify` | `SCHEDULER_BEARER_TOKEN` |
| `POST /api/etc/notify` | `SCHEDULER_BEARER_TOKEN` |

各ルートの実装時に`BearerTokenMiddleware`をルートミドルウェアとして登録し、`Authorization: Bearer <token>`ヘッダーを検証します。ヘッダーが未指定、形式不正、またはトークンが一致しない場合は、トークン値をレスポンスへ含めずHTTP 401を返します。

## メール検索

`mail_api`テーブルの`enable_flag = 1`であるルールを取得し、`target_from`をINBOX内の送信者または件名へ、大文字小文字を区別せず部分一致させます。検索結果としてメッセージのUIDとINBOXのUIDVALIDITYだけを返し、送信者、件名、本文はログや検索結果へ含めません。

ローカルのappコンテナにはPECL IMAP 1.0.3を導入します。IMAP over SSL/TLSのポート993を使用します。手動疎通確認ではINBOXを読み取り専用で参照し、メール処理APIではSlack投稿が成功するまで既読化しません。

ローカルから実IMAPへの疎通を確認する場合は、Git管理対象外の`.env`へIMAP用の4つの環境変数を設定し、Docker経由で次を実行します。

```shell
docker compose run --rm --no-deps app php bin/check-imap.php
```

このコマンドによる実IMAP接続は読み取り専用であり、メールの既読化、移動、削除を行いません。
接続に失敗した場合は、パスワード、ユーザー名、メールアドレス、ホスト名などの設定値を除去した診断情報を標準エラーへ表示します。診断情報を取得できない場合は、`IMAP connection failed.`だけを表示します。

本番接続を確認する場合は、Git管理対象外の`.env`または実行環境へIMAP用の4つの環境変数だけを設定し、XServerのPHP 8.5.5を明示して次を実行します。

```shell
/opt/php-8.5.5/bin/php bin/check-imap.php
```

成功時は`IMAP connectivity check succeeded.`だけを出力します。接続、検索、フォルダ参照に失敗した場合は、メールサーバー、アカウント、フォルダ、メールの実値を含めず、それぞれ異なるエラーで終了コード1を返します。この確認はメールの移動、削除、既読化を行いません。

メール件名はMIMEエンコードと文字コードを処理してUTF-8へ変換します。本文はmultipartを再帰的に探索し、quoted-printableまたはbase64をデコードした`text/plain`を優先して取得します。ファイル名または添付指定があるパートは本文として扱いません。`text/plain`本文はSlack投稿で推奨される長さに合わせて先頭4,000文字へ制限します。同様にmultipartを再帰的に探索し、添付ではない`text/html`本文もContent-Transfer-Encodingとcharsetを処理してUTF-8へ取得します(こちらは後述のPDF化に使うため文字数を制限しません)。`text/plain`のみのメールはHTML本文が空文字列になり、`text/html`のみのメールは本文(`text/plain`)が空文字列になります。

## メール処理履歴

メール処理履歴は、個人情報を含まないメールボックス識別子、UIDVALIDITY、UIDの組み合わせで一意に管理します。Slack投稿済みと処理完了を別に記録し、Slack投稿後にメール移動だけ失敗した場合は、保存済みの識別子を使って再投稿せず移動だけを再試行できる状態にします。この識別子は、プレーンテキストメールの通常投稿では`chat.postMessage`が返すメッセージtimestampですが、HTMLメールのPDF投稿では`files.completeUploadExternal`のレスポンスにメッセージtimestampが含まれないため、代わりに同レスポンスが返すSlackのfile ID(`files[0].id`)を保存します。どちらの場合も、値の意味に関わらず「このメールはSlackへ投稿済みである」ことを示す識別子としてのみ扱い、既存のカラム・再試行ロジックをそのまま利用します。件名、本文、送信者、メールアドレスは保存しません。

完了済み履歴は完了から90日を過ぎたものだけを削除対象とします。Slack投稿済み・移動未完了の履歴は、二重投稿防止のため完了するまで自動削除しません。

## メール処理API

`mail_api`テーブルでは、有効なメール処理ルールを次の列で管理します。

| 列 | 用途 |
| --- | --- |
| `target_from` | 送信者または件名へ部分一致させる文字列 |
| `to_folder` | INBOXからの移動先フォルダ |
| `channel_id` | 投稿先のSlackチャンネルID。`NULL`の場合はSlack投稿を行わない |
| `user_name` | Slack投稿の表示名(`chat:write.customize`の`username`) |
| `icon_url` | Slack投稿のアイコン画像URL(`chat:write.customize`の`icon_url`) |
| `prefix_format` | `user_name`の末尾へ付加する受信日時の書式。空文字列の場合は付加しない |
| `enable_flag` | ルールの有効状態 |

`POST /api/mail/process`は、有効なルールを登録順に処理します。対象メールの件名と本文を整形し、旧BvlionBatch4のメール転送元表示を復元した`username`・`icon_url`とともにSlackへ投稿します。投稿成功後に既読化して指定フォルダへ移動し、INBOXから削除します。Slack投稿に失敗したメールは移動しません。Slack投稿後の移動に失敗した場合は、処理履歴に基づいて次回の実行時にSlackへ再投稿せず、既読化と移動だけを再試行します。

メールがHTML本文を持つかどうかで投稿方法を分けます。

- HTML本文を持たないプレーンテキストのみのメールは、従来どおり件名と`text/plain`本文を整形したテキストを`chat.postMessage`で通常投稿します。
- HTML本文を持つメール(プレーンテキストと両方を持つ場合を含む)は、HTML本文を`Bvlion\CadenceXs\Mail\HtmlToPdfConverter`(Dompdf)でPDF化し、件名を紹介文とするファイルとしてSlackへ添付します。プレーンテキスト本文はこのケースでは投稿に使用しません。

PDF化・PDF投稿の詳細は次のとおりです。

- Dompdfはリモート画像・外部CSS・Webフォントの取得を無効化(`isRemoteEnabled = false`)し、JavaScriptも実行しません(`isJavascriptEnabled = false`)。HTML内の`cid:`画像は対応するinline MIMEパートから、`http` / `https`画像はcadence-xs側で取得してdata URIへ置換してからDompdfへ渡します。それ以外のスキームは取得しません。
- 外部画像の取得前には名前解決結果がすべて公開IPアドレスであることを確認し、検証済みIPアドレスへ接続先を固定します。localhost、プライベートIP、リンクローカル、予約済みIPへのアクセスは拒否し、最大3回のリダイレクト先にも同じ検証を行います。接続タイムアウトは3秒、リダイレクトを含む1画像全体のタイムアウトは10秒です。取得対象は実データも画像と判定できる`image/gif`、`image/jpeg`、`image/png`、`image/webp`に限定し、1画像2,000,000バイト、メール全体4,000,000バイトを上限とします。取得または検証に失敗した画像は置換せず、本文のPDF化を継続します。
- PDF内へ画像を描画するため、PHPのGD拡張を必須とします。
- 日本語本文を表示するため、`resources/fonts/IPAexGothic`に同梱したIPAexゴシック(TrueType、IPAフォントライセンスv1.0)をDompdfへ登録します。XServerにインストール済みのフォントには依存しません。CFFアウトラインを持つOpenType(`.otf`)フォントはDompdfでの埋め込みが不安定なため使用せず、TrueType(`.ttf`)フォントのみを同梱しています。
- Dompdfはブラウザと異なり、指定フォントにグリフがない場合の自動フォールバックを行わないため、メール本文のHTML/CSSがどのような`font-family`を指定していても(`!important`や高い詳細度を伴う場合を含む)、必ずIPAexゴシックが選択されるようにしています。CSSへ上書きルールを注入して詳細度・`!important`で競う方式ではなく、Dompdf自身が解決しうる全フォント名(`sans-serif`・`serif`・`helvetica`・`times`等、`vendor/dompdf/dompdf/lib/fonts/installed-fonts.dist.json`が持つ既定の全ファミリー名)をIPAexゴシックへ登録し直すことで、メール側がどの名前を指定してもDompdfの解決結果がIPAexゴシック以外になり得ないようにしています。それ以外の未知のフォント名は、Dompdfの既定フォールバック(`Options::setDefaultFont()`、これもIPAexゴシックに設定)へ渡ります。
- HTML本文・生成したPDFはメモリ上でのみ扱い、ディスクへの一時ファイル書き出し、ログへの出力、永続保存を行いません。
- CID / HTTP(S)画像の取得・埋め込みに失敗した場合は、原因追跡のため元の`src`と失敗理由だけをPHPのエラーログへ記録します。DNS結果、HTTP応答、リダイレクト先、MIME実測値、取得サイズ、例外メッセージ、メール件名などの詳細な調査情報は記録しません。
- HTML本文の取得段階(`Bvlion\CadenceXs\Mail\MimeMessageDecoder`)とDompdfへ渡す直前(`Bvlion\CadenceXs\Mail\HtmlToPdfConverter::MAX_HTML_BYTES`、5,000,000バイト、約4.8MiB)の両方でサイズを制限します。Dompdfは入力HTMLサイズによって数倍〜十数倍のメモリを使用することがあり、実行環境のPHP `memory_limit`も未確認のため、5,000,000バイトという値はDompdfのレンダリングが安全であることを保証するものではなく、メモリ枯渇や実行時間超過のリスクを抑えるための運用上の上限です。
  - `MimeMessageDecoder`は、HTMLパートを`imap_fetchbody()`で取得する前にIMAPが宣言するパートサイズ(`part->bytes`、RFC 3501でtext系パートに必須の項目)を確認し、超過時は本文取得自体を行わずに失敗させます。取得後も、base64/quoted-printableのデコード前後、UTF-8への文字コード変換後の各段階でバイト数を確認します。転送エンコード状態(base64・quoted-printableでかさ増しされた状態)の上限は、base64の4/3倍やquoted-printableの再現しにくい増加を考慮し、最終的なUTF-8 HTMLの上限(5,000,000バイト)より大きい値(4倍)を用い、デコード後・変換後は最終上限(5,000,000バイト)で確認します。宣言サイズが取得できない場合は、無制限扱いにはせず失敗させます。
  - いずれの段階で上限を超えた場合も、HTMLを途中で切って不完全なPDFを生成することはせず、そのメール1件だけを本文・秘密情報を含まない`RuntimeException`で失敗させ、既読化・移動・完了記録を行わずに後続の対象メール処理を継続します。
- IPAexゴシックの登録は、`FontMetrics::registerFont()`(呼び出しごとにフォント本体をディスクへ書き出す)を1回だけ行い、上記の全フォント名(14ファミリー×normal/bold/italic/bold-italicの4書体=56通り)は、その1回で生成された同じキャッシュ済みフォント・メトリクスを参照する別名として`FontMetrics::setFontFamily()`(`installed-fonts.json`という小さなJSONの参照情報だけを保存し、フォント本体やメトリクスファイルは複製しない)へ設定します。`registerFont()`をフォント名の数だけ呼ぶと、内容が同一でも呼び出しごとに新しいコピーがディスクへ書き出されるため、この方式でIPAexゴシック本体(約6MB)の重複コピーを防いでいます。
- Slackへのアップロードは、廃止済みの`files.upload`ではなく、次の3工程で行います。
  1. `files.getUploadURLExternal`でアップロードURLとfile IDを取得します。
  2. 取得したURLへPDFバイナリを`POST`します(この工程はSlack Bot Tokenを使用しません)。
  3. `files.completeUploadExternal`で対象チャンネルへ共有します。`channel_id`・`initial_comment`(件名を紹介する投稿本文)に加え、プレーンテキスト投稿と同じ`username`・`icon_url`を指定し、`chat:write.customize`スコープで表示名・アイコンを上書きします。
- アップロードするファイル名は固定値(`mail.pdf`)とし、IMAP UID・メールアドレスなど個人情報につながる値を含めません。
- 3工程のいずれかが失敗した場合はメール全体をSlack投稿失敗として扱い、既読化・移動・処理履歴の更新を行いません(`failure_count`に加算)。

`channel_id`が`NULL`のルールに一致したメールは、Slack投稿(および表示名・アイコンの生成)を行わずに既読化・フォルダ移動・処理完了記録だけを行います。

Slack投稿時の表示名は、旧BvlionBatch4の`Mail#getSlackUserName()`と同じ規則で生成します。`prefix_format`が空文字列の場合は`user_name`のみ、空でない場合は`user_name`の末尾へメール受信日時を`Asia/Tokyo`で整形した文字列を付加します。`prefix_format`はJava/Apache Commons `FastDateFormat`(`java.text.SimpleDateFormat`相当)のパターンであり、PHPの`DateTimeInterface::format()`とは記号の意味が異なるため、`Bvlion\CadenceXs\Mail\LegacyDateFormatConverter`が旧パターンのトークンを直接解釈し、日時文字列を組み立てます(PHPの書式文字列へ変換して`format()`に渡す方式ではありません)。受信日時は`imap_fetch_overview()`が返す`udate`(IMAPサーバーのINTERNALDATE)から取得します。旧`receivedDate`と同じ値であり、メールヘッダーの`Date`(送信日時)とは意味が異なるため使用しません。`prefix_format`が空でないにもかかわらず受信日時を取得できない場合は、旧BvlionBatch4の`MailUtil#getSlackUserName()`と同じく`user_name`のみへフォールバックし、そのままSlack投稿・既読化・フォルダ移動を継続します(メール処理自体は失敗させません)。

処理はHTTPリクエスト内で同期実行し、Bearer Tokenには`SCHEDULER_BEARER_TOKEN`を使用します。応答はHTTP 200のJSONで、全メールの処理結果と失敗件数を返します。

```json
{
  "success": true,
  "failure_count": 0
}
```

## 旧環境データの移行

旧環境のデータを本番DBへ移行する手順は[旧環境データの移行](docs/legacy-data-migration.md)を参照してください。実データ・認証情報はリポジトリへ含めず、移行専用の作業ディレクトリで完結させます。

## ローカル実行

ローカルPCにはDockerのみ必要です。PHPとComposerをローカルPCへインストールする必要はありません。

appコンテナをビルドし、依存関係をインストールします。

```shell
docker compose build app
docker compose run --rm app composer install
```

Docker Composeでアプリケーションを起動します。

```shell
docker compose up app
```

ブラウザで`http://127.0.0.1:8080/undefined-route`へアクセスすると、JSON形式の404エラーが返ります。

アプリケーションを停止します。

```shell
docker compose down
```

構文確認、コーディング規約の確認、テストは次のコマンドで実行します。

```shell
docker compose run --rm app composer lint
docker compose run --rm app composer style
docker compose run --rm app composer test
```

Dockerはローカル開発でのみ使用します。本番環境はDocker化せず、XServerのPHP 8.5.5を使用します。詳細は[本番実行環境](docs/production-environment.md)を参照してください。

## 検証環境（`make check`）

構文確認・コーディング規約の確認・マイグレーション適用・テストを、開発環境から分離された検証専用のCompose環境で一括実行できます。

```shell
make check
```

- `make check`は`compose.check.yaml`を検証専用のCompose project（`cadence-xs-check`）で実行します。開発用`compose.yaml`が使うcontainer・network・volume・host port（8080番）とは別のprojectであり、開発用の`database` volumeを共有しません。検証用DBは検証専用の使い捨てvolumeを使用します。
- 検証用のappコンテナは実`.env`を読み込みません。`.env.example`の架空値だけを`/app/.env`へread-onlyで重ね、Composeの変数展開にも`--env-file .env.example`を使用します。
- 成功・失敗にかかわらず、`make check`終了時に検証専用project（`cadence-xs-check`）のcontainer・network・volumeだけをcleanupします。開発中の`compose.yaml`側のcontainer・DBには一切影響しません。
- GitHub Actionsのcadence-xs専用workflow（リポジトリルートの`.github/workflows/cadence-xs-ci.yaml`、表示名`cadence-xs CI`）はPull Requestとmainへのpushで必須チェック`cadence-xs-test`を起動します。`cadence-xs/`またはCI定義に変更がある場合だけ、`cadence-xs/`で同じ`make check`を実行します。ルートREADMEのみなど無関係な変更では重い検証をスキップし、変更判定が成功すればジョブを成功させます。変更判定や検証が失敗した場合はジョブを失敗させます。リポジトリルートからは`make -C cadence-xs check`を実行します。

`make check`が異常終了してcleanupが行われなかった場合は、検証専用projectだけを対象に手動でcleanupできます。

```shell
make check-clean
```

### 配置変更後の既存ローカル環境

開発用Compose project名は`cadence-xs`に固定し、`make db-wipe`も同じprojectだけを対象にします。旧配置のproject名は、明示指定がなければcheckoutディレクトリ名に依存していました。旧container・network・volumeは自動で移行・削除しません。

利用者は既存の`.env`を`cadence-xs/.env`へ安全に移し、権限を維持してください。旧開発環境を使用している場合は、既存projectと`database` volumeを確認し、必要なデータを非公開の場所へバックアップしてから、旧環境をvolumeを残して停止し、新しいprojectへ復元してください。旧環境が8080番を使用したままでは新環境を起動できません。project名を変更しただけでは既存DBデータは引き継がれず、新しい`cadence-xs_database` volumeが作られます。DB名などの設定は既存`.env`を引き継ぎます。

`vendor` volumeも別になるため、新配置で`composer install`を実行してください。旧volumeは復元・動作確認が済むまで保持し、削除を移行手順に含めません。既存projectの明示指定や`COMPOSE_PROJECT_NAME`を継続すると固定名を上書きするため、通常の開発と`db-wipe`の対象を`cadence-xs`へ合わせてください。

## 開発用データベースの永続化と初期化

`database` volumeにより、通常の`docker compose down`（`--volumes`を付けない停止）やコンテナの再作成では開発用DBデータは失われません。開発用DBのデータを完全に削除する場合だけ、明示的な破壊操作用コマンドを使用します。

```shell
make db-wipe CONFIRM=yes
```

`CONFIRM=yes`を指定しない場合はエラーで停止し、削除を実行しません。このコマンドは開発用の`database` volumeだけを対象とし、appコンテナや検証用Composeプロジェクト（`make check`）には触れません。削除後にDBを再作成する場合は、「データベースとマイグレーション」節の手順を再実行してください。

起動中の開発用Docker環境（container・network・volume）の再作成・削除、開発用`database` volumeの削除、実`.env`・実データベース・Slack/IMAPなど実外部サービスへの接続は、利用者の明示的な許可なしに行いません。事故・中断・確認事項が発生した場合は、日本語で具体的に報告します。

## 本番デプロイ

`cadence-xs-v*`形式のタグをpushすると、GitHub Actionsがそのタグの`cadence-xs/`を取得し、SSH経由の`rsync`でXServerへ配備します。タグのソース取得と配備commitの記録はActions上で行います。初回のサーバー設定を済ませた後は、タグのpushで配備を実行します。切り戻しはActionsから既存タグを指定します。

### 配置の考え方

- ドメインのドキュメントルート(`public_html`)は固定であり、変更できません。ここには公開してよいファイルだけを置きます。
- アカウントホーム配下で`public_html`の外にある配備先の親ディレクトリを`<deploy-directory>`と表記します。`<app-directory>`は`<deploy-directory>/cadence-xs`です。アプリ本体と`.env`はこのディレクトリに配置します。実際の絶対パスはGitHub Secretsで管理します。
- `public_html`には次の2つだけを配置します。
  - `index.php`: `<app-directory>/public/index.php`へのシンボリックリンク
  - `.htaccess`: `<app-directory>/public/.htaccess`をコピーした通常ファイル
- 実機で確認できたのは、`public_html`内のシンボリックリンク経由で`public_html`外のPHPファイルを実行した場合に、PHPの`__DIR__`が実体側のディレクトリで解決されることだけです。`.htaccess`をシンボリックリンクにした場合にApacheがRewriteや`Authorization`ヘッダー転送を同様に処理するかは確認していないため、`.htaccess`はシンボリックリンクにせず、`public_html`直下へ通常ファイルとして配置します。この方式(方式A)により、`public/index.php`はコード変更なしでそのまま利用できます。

### 初回デプロイ

1. SSHでログインし、公開領域外に`<app-directory>`を作成します。このディレクトリの親を`DEPLOY_PATH`に指定します。

    ```shell
    mkdir -p '<app-directory>'
    ```

2. 専用のComposerを、検証済みチェックサムでcadence-xs専用の非公開ツールディレクトリへ配置します。共有Composerは使用・更新しません。Composerの公式インストーラー検証手順に沿って、ダウンロード・SHA-384検証・インストール・後始末を1つのスクリプトで実行します。処理全体をサブシェル`( ... )`で囲んでいるため、途中で失敗しても現在のSSH接続(親シェル)は終了しません。ツールディレクトリの絶対パスは、貼り付け後の対話プロンプトで入力します(コマンド内に埋め込みません)。

    ```shell
    (
        set -euo pipefail

        read -rp "Composerを配置する専用ツールディレクトリの絶対パスを入力してEnter: " TOOLS_DIRECTORY
        mkdir -p "$TOOLS_DIRECTORY"
        cd "$TOOLS_DIRECTORY"

        COMPOSER_SETUP_FILE="composer-setup.php"
        trap 'rm -f "$COMPOSER_SETUP_FILE"' EXIT

        EXPECTED_SIGNATURE="$(/opt/php-8.5.5/bin/php -r "echo file_get_contents('https://composer.github.io/installer.sig');")"
        if [ -z "$EXPECTED_SIGNATURE" ]; then
            echo 'ERROR: Could not retrieve the expected Composer installer signature.' >&2
            exit 1
        fi

        if ! /opt/php-8.5.5/bin/php -r "exit(copy('https://getcomposer.org/installer', '$COMPOSER_SETUP_FILE') ? 0 : 1);"; then
            echo 'ERROR: Could not download the Composer installer.' >&2
            exit 1
        fi

        if [ ! -f "$COMPOSER_SETUP_FILE" ]; then
            echo 'ERROR: Composer installer file is missing after download.' >&2
            exit 1
        fi

        ACTUAL_SIGNATURE="$(/opt/php-8.5.5/bin/php -r "echo hash_file('sha384', '$COMPOSER_SETUP_FILE');")"
        if [ -z "$ACTUAL_SIGNATURE" ]; then
            echo 'ERROR: Could not compute the Composer installer signature.' >&2
            exit 1
        fi

        if [ "$EXPECTED_SIGNATURE" != "$ACTUAL_SIGNATURE" ]; then
            echo 'ERROR: Composer installer signature mismatch.' >&2
            exit 1
        fi

        /opt/php-8.5.5/bin/php "$COMPOSER_SETUP_FILE" --install-dir="$TOOLS_DIRECTORY" --filename=composer.phar
    )
    COMPOSER_SETUP_STATUS=$?
    if [ "$COMPOSER_SETUP_STATUS" -ne 0 ]; then
        echo 'Composer setup failed. See the error above before continuing.' >&2
    fi
    ```

    `trap`により、成功・失敗のいずれでも`composer-setup.php`は削除されます。署名取得失敗、ダウンロード失敗、ファイル不在、署名計算失敗、署名不一致、Composerインストール失敗のいずれかが起きた場合はサブシェル内で非ゼロの終了コードとなり、インストールへは進みません。`COMPOSER_SETUP_STATUS`が`0`であることを確認してから次の手順へ進んでください。

3. `<app-directory>/.env`を作成し、「環境設定」と「ETC利用明細通知」節に従って本番値を設定します。キーの一覧は配備するタグの`cadence-xs/.env.example`で確認できます。作成した`.env`の権限は600にします。
4. `public_html`に、配備後の`<app-directory>/public/index.php`を指すシンボリックリンクを作成します。`.htaccess`は配備時に通常ファイルとしてコピーします。

    ```shell
    ln -s '<app-directory>/public/index.php' '<public_html-directory>/index.php'
    ```

5. 「必要なGitHub Secrets」を登録し、新しい`cadence-xs-v*`タグをpushします。Actionsの配備と未認証疎通確認の成功を確認します。

### 自動デプロイ(`cadence-xs-v*`タグpush)

`cadence-xs-v*`形式のタグをpushすると、GitHub Actions(`.github/workflows/cadence-xs-deploy.yaml`)が次を自動実行します。

1. runnerがpushイベントのcommitを取得します。手動のRun workflowでは、入力した既存の`cadence-xs-v*`タグを取得します。
2. SSHのホスト鍵を照合し、`rsync`で対象の`cadence-xs/`を`<app-directory>`へ転送します。タグからなくなった配備対象のファイルも削除します。`.env`、`.env.*`（`.env.example`を除く）、`vendor`、`composer.phar`、`database/dumps`、`.git`、PHPUnitのキャッシュは転送と削除の対象外です。
3. XServerの`<app-directory>`で、`/opt/php-8.5.5/bin/php`と専用Composerを使い、`composer install --no-dev --optimize-autoloader --classmap-authoritative`を実行します。次に`bin/migrate.php`で未適用のマイグレーションを適用し、既存の適用履歴を引き継ぎます。
4. `<app-directory>/public/.htaccess`を公開ディレクトリへコピーし、既存の`index.php`のリンクを使います。
5. runnerの`bin/check-deploy-connectivity.sh`が3つのAPIへ未認証POSTを送り、すべてHTTP 401であることを確認します。配備結果にはタグとcommitを記録します。

#### 通常のリリース手順

リリースしたいcommitへタグを作成してpushするだけで、そのcommitの`cadence-xs/`が本番へ反映されます。

```shell
git tag cadence-xs-v1.0.1
git push origin cadence-xs-v1.0.1
```

#### 必要なGitHub Secrets

自動デプロイを使うには、事前に次のGitHub Secretsをリポジトリへ登録します。

| Secret | 用途 |
| --- | --- |
| `DEPLOY_SSH_HOST` | XServerのSSH接続先ホスト |
| `DEPLOY_SSH_PORT` | SSH接続ポート |
| `DEPLOY_SSH_USER` | SSH接続ユーザー名 |
| `DEPLOY_SSH_PRIVATE_KEY` | cadence-xsデプロイ専用のSSH秘密鍵 |
| `DEPLOY_SSH_KNOWN_HOSTS` | 接続先のhost keyを検証するためのknown_hostsエントリ |
| `DEPLOY_PATH` | 公開領域外の親ディレクトリ（`<deploy-directory>`）の絶対パス。配備先はその配下の`cadence-xs/` |
| `DEPLOY_COMPOSER_PATH` | 本番に配置済みのcadence-xs専用Composer(`composer.phar`)の絶対パス |
| `DEPLOY_PUBLIC_PATH` | 公開ディレクトリ(`public_html`)の絶対パス |
| `DEPLOY_BASE_URL` | デプロイ後の未認証疎通確認に使用する本番URL |

SSH鍵とホスト鍵はcadence-xsの既存設定を使用します。初めて設定する場合は、配備専用のSSH鍵を作成して公開鍵をXServerへ登録します。サーバーで `rsync --version` を実行し、利用できることを確認します。公開先は`DEPLOY_PUBLIC_PATH`で指定します。配備先・公開先・Composerのパスと本番URLはGitHub Secretsで管理します。

#### 既存環境からの切り替え

1. 旧方式からの切り替えでは、既存の`DEPLOY_PATH`、公開先、専用Composer、DB、APIの認証値を引き継ぎます。現在の`<app-directory>`と公開用`index.php`のリンク先を確認します。従来のGit管理ディレクトリは現在の場所に置いたままにできます。
2. Issue #87以前の配置を使用している場合は、`<app-directory>`を作成し、旧ルートの`.env`をバックアップしてから`<app-directory>/.env`に配置します。既存の`.env`がある場合は内容を確認し、運用値を引き継ぎます。メンテナンス時間内に公開用`index.php`のリンク先を`<app-directory>/public/index.php`へ切り替えます。
3. `<app-directory>`内で上記の除外パス以外に独自の設定やデータを保管している場合は、初回配備前に公開領域外かつ配備先の外へ移します。
4. 新方式を含むcommitに新しい`cadence-xs-v*`タグを付けてpushし、Actionsの配備と疎通確認を確認します。DBと適用済みマイグレーションの履歴は同じものを使用します。ETC履歴の初期投入は「本番切り替え」の手順に従います。

### 切り戻し

1. 過去の成功した配備ログで戻すタグを確認します。GitHub Actionsの`cadence-xs Production Deploy`でRun workflowを選び、ブランチを`main`、`release_tag`をその既存の`cadence-xs-v*`タグに指定します。
2. Actionsがそのタグの`cadence-xs/`を配備し、専用Composerで依存関係を合わせます。未適用マイグレーションの確認、公開用`.htaccess`の反映、未認証疎通確認も同じworkflowで実行します。
3. DBに適用済みの変更は保持されます。戻すアプリが現在のスキーマに対応していることを、切り戻し前に確認してください。DBの復旧が必要な場合は、別途バックアップからの復元や追加マイグレーションを検討します。

### ログの扱い

- ETC利用明細通知の実行結果は既存DBに保存します。詳細は[ETC利用明細通知](#etc利用明細通知)を参照してください。
- 現在のアプリケーションは、独自のログファイルを生成しません。`bootstrap/app.php`はSlimのエラーミドルウェアをログ出力無効(`logErrors: false`)で登録しており、Monolog等のロギングライブラリも導入していません(`composer.json`で確認済み)。
- CLIコマンド(`bin/migrate.php`、`bin/check-slack.php`、`bin/check-imap.php`)の実行結果・エラーは、標準出力または標準エラーへ出力されるだけで、ファイルへは書き込みません。
- HTTPアクセスの記録や、PHP/Apacheレベルの未捕捉エラーは、アプリケーションではなくXServer側のアクセスログ・エラーログで確認します。ただし、そのログの具体的な保存先(絶対パス)は、`docs/production-environment.md`を含め今回確認できた事実の範囲には含まれていません。**推測でパスを記載することはできないため、XServerのサーバーパネルまたは公式ドキュメントで確認してください。** 確認できた内容は、必要に応じて`docs/production-environment.md`へ追記することを想定しています。
- Bearer Token、Slack Bot Token、IMAPパスワードなどの秘密情報、メール本文・メールアドレスなどの個人情報を、独自ログへ保存する実装は存在しません。既存の疎通確認コマンド(`bin/check-slack.php`、`bin/check-imap.php`)も、失敗時の診断情報から設定値そのものを除去する実装になっています(「Slack App設定」「メール検索」節を参照)。

### HTMLメールPDF変換のローカル確認

保存したHTMLメールを既存の`HtmlToPdfConverter`へ直接渡して、PDFを確認できます。

```shell
/opt/php-8.5.5/bin/php bin/convert-html-to-pdf.php <html-file> [pdf-file]
```

`pdf-file`を省略すると、入力ファイル名へ`.pdf`を付加したパスへ出力します。外部画像の取得、取得失敗時のfallbackはメール処理時と同じ変換処理を使用します。出力先は標準出力に表示されます。

### /healthに依存しない疎通確認

`/health`エンドポイントは実装しません。疎通確認は次の手順で行います。

#### 0. 外部サービス疎通の補助確認(任意・推奨)

API疎通確認の前に、Slack・IMAPそれぞれの外部サービスへの到達性を単体で確認しておくと、問題が起きた際の切り分けに役立ちます。

```shell
/opt/php-8.5.5/bin/php bin/check-slack.php
/opt/php-8.5.5/bin/php bin/check-imap.php
```

それぞれ専用の環境変数だけを使用し、既存のAPIやデータベースには触れません(詳細は「Slack App設定」「メール検索」節を参照)。

#### 1. 未認証確認

メール・記念日・ETCの3つのAPIすべてが、Authorizationヘッダーなしで401を返すことを確認します。これで確認できるのは、ルーティングとBearer Token認証による拒否が機能していることです。`Authorization`ヘッダーが`.htaccess`のRewriteによってPHPまで到達しているかどうかは、この時点では確認できません(ヘッダーがまったく転送されていなくても、未指定の場合と同じ401になるためです)。ヘッダー転送の確認は、後述の「認証済み確認」で正しいBearer Tokenを使ったリクエストが成功することによって行います。

`cadence-xs-v*`タグpushと手動切り戻しでは、配備後にこの確認を`bin/check-deploy-connectivity.sh`が自動実行し、3件のいずれかが401以外の場合はGitHub Actions全体を失敗させます。このスクリプトはBearer Tokenを一切使用せず、Slack投稿・IMAP処理・DB更新などの副作用も発生させません。GitHub Actions専用ではなく、ローカルやSSH先から手動実行する場合にも同じスクリプトを再利用できます。

```shell
bin/check-deploy-connectivity.sh https://<domain>
# または
DEPLOY_BASE_URL=https://<domain> bin/check-deploy-connectivity.sh
```

内部では次と同等のcurlリクエストを送り、3件とも`HTTP 401`であることを確認します(いずれか1件でも401以外なら非ゼロ終了します)。

```shell
curl -i -X POST https://<domain>/api/mail/process
curl -i -X POST https://<domain>/api/dating/notify
curl -i -X POST https://<domain>/api/etc/notify
```

#### 2. 認証済み確認

この確認は`cadence-xs-v*`タグpushと手動切り戻しには含まれません。正規のBearer Tokenを使った本番APIの実行、`bin/check-slack.php`による実際のSlack投稿、IMAPでのメール既読化・移動などの副作用を伴う確認は、デプロイのたびに自動実行せず、必要な場合だけ利用者が手動で行います。

副作用(実際のSlack投稿・メールの既読化や移動)を発生させない状態を用意したうえで、正規のBearer Tokenを付与して確認します。正しいBearer Tokenを付与したリクエストが期待どおりの応答を返すことにより、`Authorization`ヘッダーが`.htaccess`のRewriteを経由してPHPまで到達していることも合わせて確認できます。

- **記念日通知**: `dating`テーブルに該当データがない状態(初回デプロイ直後など)で実行し、投稿が発生せずHTTP 204が返ることを確認します。

    ```shell
    curl -i -X POST https://<domain>/api/dating/notify \
      -H "Authorization: Bearer <SCHEDULER_BEARER_TOKEN>"
    ```

- **メール処理**: `mail_api`テーブルに`enable_flag = 1`の行がない状態で実行します。有効なルールが1件もない場合、IMAPへ接続せずに即座に応答するため、IMAP接続やSlack投稿を発生させずに確認できます。

    ```shell
    curl -i -X POST https://<domain>/api/mail/process \
      -H "Authorization: Bearer <SCHEDULER_BEARER_TOKEN>"
    ```

    `{"success":true,"failure_count":0}`とHTTP 200を確認します。

## 開発運用

- 1つのIssueにつき、1つのブランチと1つのPRを作成します。
- PRはユーザーの明示的な承認を得るまでマージしません。
- Issueに記載された範囲を最小差分で実装し、明示されていない横展開は行いません。

## Publicリポジトリの運用

- 本番値、個人情報、秘密情報をコミットしません。
- Issue、PR、テスト、fixture、ログ、SQLにも実データを含めません。
- 認証情報、Webhook、チャンネルID、メール内容、通知文面、データベースの本番値は、リポジトリ外の安全な場所で管理します。
- サンプルやテストには、実データから生成していない架空の値を使用します。
