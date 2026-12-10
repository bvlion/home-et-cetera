#!/usr/bin/env bash
# GitHub Actionsのrunnerで、配備対象タグのチェックアウトを作業ディレクトリとして実行する。

set -euo pipefail

if [[ "$DEPLOY_PATH" != /* || -z "${DEPLOY_PATH//\//}" ]]; then
    echo 'DEPLOY_PATH must be an absolute directory path below the server root.' >&2
    exit 1
fi
app_directory="${DEPLOY_PATH%/}/cadence-xs"

test -f cadence-xs/composer.lock
test -f cadence-xs/bin/migrate.php
test -f cadence-xs/public/index.php
test -f cadence-xs/public/.htaccess

ssh_config="$HOME/.ssh/cadence-xs-deploy.conf"
trap 'rm -f "$HOME/.ssh/deploy_key" "$ssh_config"' EXIT
(
    umask 077
    mkdir -p "$HOME/.ssh"
    printf '%s\n' "$DEPLOY_SSH_PRIVATE_KEY" > "$HOME/.ssh/deploy_key"
    unset DEPLOY_SSH_PRIVATE_KEY
    printf '%s\n' "$DEPLOY_SSH_KNOWN_HOSTS" > "$HOME/.ssh/known_hosts"
    chmod 600 "$HOME/.ssh/deploy_key" "$HOME/.ssh/known_hosts"

    cat > "$ssh_config" <<EOF
Host cadence-xs-deploy
    HostName $DEPLOY_SSH_HOST
    Port $DEPLOY_SSH_PORT
    User $DEPLOY_SSH_USER
    IdentityFile "$HOME/.ssh/deploy_key"
    UserKnownHostsFile "$HOME/.ssh/known_hosts"
    StrictHostKeyChecking yes
    BatchMode yes
EOF
)
unset DEPLOY_SSH_PRIVATE_KEY
deployed_commit="$(git rev-parse HEAD)"

# 同期前に配備先と既存の実行環境を確認する。
{
    printf 'app_directory=%q\n' "$app_directory"
    printf 'DEPLOY_COMPOSER_PATH=%q\n' "$DEPLOY_COMPOSER_PATH"
    printf 'DEPLOY_PUBLIC_PATH=%q\n' "$DEPLOY_PUBLIC_PATH"
    cat <<'REMOTE'
set -euo pipefail
if [[ ! -d "$app_directory" || -L "$app_directory" ]]; then
    echo 'The cadence-xs destination must be an existing directory.' >&2
    exit 1
fi
command -v rsync >/dev/null
test -x /usr/bin/php8.5
test -f "$DEPLOY_COMPOSER_PATH"
test -r "$DEPLOY_COMPOSER_PATH"
test -d "$DEPLOY_PUBLIC_PATH"
if [[ -L "$DEPLOY_PUBLIC_PATH/.htaccess" ||
    ( -e "$DEPLOY_PUBLIC_PATH/.htaccess" && ! -f "$DEPLOY_PUBLIC_PATH/.htaccess" ) ]]; then
    echo 'The public .htaccess must be a regular file.' >&2
    exit 1
fi
REMOTE
} | ssh -F "$ssh_config" cadence-xs-deploy bash -s

# 非公開設定やサーバーで管理するファイルを転送・削除から除外する。
rsync --archive --no-owner --no-group --no-perms --checksum --delay-updates --delete-delay -s \
    --include='/.env.example' --exclude='/.env' --exclude='/.env.*' \
    --exclude='/.git' --exclude='/vendor' --exclude='/composer.phar' \
    --exclude='/database/dumps' --exclude='/.phpunit.cache' --exclude='/.phpunit.result.cache' \
    -e "ssh -F '$ssh_config'" -- cadence-xs/ "cadence-xs-deploy:$app_directory/"

{
    printf 'app_directory=%q\n' "$app_directory"
    printf 'DEPLOY_COMPOSER_PATH=%q\n' "$DEPLOY_COMPOSER_PATH"
    printf 'DEPLOY_PUBLIC_PATH=%q\n' "$DEPLOY_PUBLIC_PATH"
    cat <<'REMOTE'
set -euo pipefail
PHP_BIN=/usr/bin/php8.5
cd "$app_directory"
"$PHP_BIN" "$DEPLOY_COMPOSER_PATH" install --no-dev --optimize-autoloader --classmap-authoritative
if ! "$PHP_BIN" -d display_errors=0 bin/migrate.php 2>/dev/null; then
    echo 'Database migration failed. See the private cadence-xs and PHP logs on the server.' >&2
    exit 1
fi
cp public/.htaccess "$DEPLOY_PUBLIC_PATH/.htaccess"
REMOTE
} | ssh -F "$ssh_config" cadence-xs-deploy bash -s

printf 'Deployed tag=%s commit=%s\n' "$RELEASE_TAG" "$deployed_commit"
