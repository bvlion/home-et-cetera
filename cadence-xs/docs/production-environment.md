# 本番実行環境

| 項目 | 設定 |
| --- | --- |
| HTTP | XServerのPHP 8.5系（CGI/FastCGI） |
| CLI | `/usr/bin/php8.5` |
| データベース | MySQL 5.7系 |
| 依存関係 | 専用Composer 2を`/usr/bin/php8.5`で実行 |
| 配備 | GitHub ActionsからSSH経由で`rsync`を実行 |

PHPの要求は`composer.json`の`^8.5`です。必要な拡張はcurl、DOM、GD、IMAP、mbstring、PDO、pdo_mysqlです。HTTPとCLIで有効にします。CLIでロック済みの本番依存が要求するPHPと拡張を確認するには、アプリのディレクトリで次を実行します。 [XServerのコマンドパス](https://www.xserver.ne.jp/manual/man_program_soft.php) · [Composerの実行環境確認](https://getcomposer.org/doc/03-cli.md#check-platform-reqs)

```shell
/usr/bin/php8.5 '<専用Composerの絶対パス>' check-platform-reqs --lock --no-dev
```

## 配置と公開

- `DEPLOY_PATH`で指定する公開領域外の親ディレクトリに`cadence-xs/`を配備します。アプリ、`.env`、依存関係はその配下に置きます。
- `public_html/index.php`はアプリの`public/index.php`を指すシンボリックリンクです。`public_html/.htaccess`は配備時にコピーする通常ファイルです。ApacheのRewriteで認証ヘッダーをPHPへ転送します。
- ソースの取得はGitHub Actionsで行います。XServerでは既存の専用Composerと`bin/migrate.php`を実行します。 [本番デプロイ手順](../README.md#本番デプロイ)

## エラーログ

- PHP標準のエラーログに加え、公開範囲外の `<DEPLOY_PATH>/cadence-xs-logs/error-YYYY-MM-DD.log` にも日本時間の日付単位で保存します。
- 専用ログは `rsync` の同期先 `<DEPLOY_PATH>/cadence-xs/` の外にあり、配備・切り戻しの影響を受けません。実行ユーザーが `cadence-xs-logs/` を作成して書き込める権限を確保します。 [ログの確認と保持期間](../README.md#運用時の確認)
