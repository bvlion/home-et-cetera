#!/usr/bin/env bash
#
# 配備後のAPIへ認証なしでPOSTし、HTTP 401が返ることを確認する。
# 実際のBearerトークンを送らないため、Slack投稿、IMAP・ETCへの接続、データベースへの書き込みは発生しない。
#
# 使用方法
#   bin/check-deploy-connectivity.sh <base-url>
#   DEPLOY_BASE_URL=<base-url> bin/check-deploy-connectivity.sh
#
# curlがあれば、GitHub Actions、ローカルシェル、配備先のSSHセッションから実行できる。

set -euo pipefail

BASE_URL="${1:-${DEPLOY_BASE_URL:-}}"

if [ -z "${BASE_URL}" ]; then
    echo "Usage: $0 <base-url> (or set DEPLOY_BASE_URL)" >&2
    exit 1
fi

ENDPOINTS=(
    "/api/mail/process"
    "/api/dating/notify"
    "/api/etc/notify"
)

FAILED=0

for endpoint in "${ENDPOINTS[@]}"; do
    url="${BASE_URL%/}${endpoint}"
    status="$(curl -sS -o /dev/null -w '%{http_code}' -X POST "${url}")"

    if [ "${status}" = "401" ]; then
        echo "OK  401 ${endpoint}"
    else
        echo "NG  ${status} ${endpoint}" >&2
        FAILED=1
    fi
done

if [ "${FAILED}" -ne 0 ]; then
    echo "Unauthenticated connectivity check failed." >&2
    exit 1
fi

echo "Unauthenticated connectivity check succeeded (${#ENDPOINTS[@]}/${#ENDPOINTS[@]} returned 401)."
