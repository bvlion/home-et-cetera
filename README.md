# home-et-cetera

個人・家庭内向けのサービスを管理するモノレポです。サービスごとに実行環境、開発手順、デプロイを管理します。

## サービス

| サービス | 役割 | 手順 |
| --- | --- | --- |
| `cadence-xs/` | XServer上でメール処理・記念日通知・ETC利用明細通知を実行するHTTP API | [README](cadence-xs/README.md) |
| `cloud-concierge/` | Firebaseで家庭内の操作を取り次ぐサービス | [README](cloud-concierge/README.md) |
| `cloud-glance/` | Googleログイン付きの単発質問・Slack共有サービス | [README](cloud-glance/README.md) |
| `pi-steward/` | Raspberry Piで家庭内機器の操作と通知を実行する常駐サービス | [README](pi-steward/README.md) |

## 開発と検証

共通ルールは[AGENTS.md](AGENTS.md)を、個別の作業ルールは各サービスのAGENTS.mdを参照してください。

Pull Requestと`main`へのpushでは、サービスごとのチェックが起動します。対象パスの変更がある場合に各サービスの検証を実行します。

| チェック | 主な検証 |
| --- | --- |
| `cadence-xs-test` | `make -C cadence-xs check` |
| `cloud-concierge-test` | Node.js 24での依存関係の導入とlint |
| `cloud-glance-test` | Node.js 22での静的検証とエミュレーター試験 |
| `pi-steward-test` | Node.js 22での既存テスト、構文検査、ShellCheck |

## デプロイ

cadence-xsは`cadence-xs-v*`タグを起点に、GitHub Actionsが`cadence-xs/`だけをXServerへ配備します。他サービスの実行・配備方法は専用READMEを参照してください。 [cadence-xsのデプロイ手順](cadence-xs/README.md#本番デプロイ)
