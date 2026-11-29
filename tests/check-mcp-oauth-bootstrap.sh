#!/usr/bin/env bash
set -euo pipefail

repo_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
image="$(awk '$1 == "FROM" && $2 ~ /^php:/ {print $2; exit}' "$repo_root/docker/php/Dockerfile")"

export POSTGRES_PASSWORD=fixture-postgres-password REDIS_PASSWORD=fixture-redis-password
export REDIS_URL=redis://redis:6379/0 WHATSAPP_CONNECTOR_API_TOKEN=fixture-connector-token-32-characters
export WHATSAPP_CONNECTOR_CALLBACK_TOKEN=fixture-callback-token-32-characters

compose_setting() {
    docker compose --env-file "$repo_root/.env.example" -f "$repo_root/$1" config --no-env-resolution --format json |
        jq -er '.services.app.environment.MCP_ENABLED'
}
unset MCP_ENABLED
for file in compose.yaml compose.vps.yaml; do
    [[ "$(compose_setting "$file")" == true ]]
    [[ "$(MCP_ENABLED=false compose_setting "$file")" == false ]]
done
enabled="$(compose_setting compose.yaml)"
disabled="$(MCP_ENABLED=false compose_setting compose.vps.yaml)"

# Exercise the real entrypoint and Artisan as www-data on a fresh volume. The
# Apache probe only marks the handoff; the proxy regression covers Apache HTTP.
docker run --rm -i --network none --env "ENABLED=$enabled" --env "DISABLED=$disabled" \
    --env APP_ENV=testing --env APP_URL=https://mcp.example.test --env LOG_CHANNEL=stderr \
    --mount "type=bind,source=$repo_root,target=/var/www/grupizo,readonly" \
    --tmpfs /var/www/grupizo/storage --tmpfs /var/www/grupizo/bootstrap/cache \
    --workdir /var/www/grupizo --entrypoint /bin/sh "$image" -se <<'SH'
groupadd --gid 1000 grupizo
usermod -a -G grupizo www-data
mkdir /tmp/mcp-probe
printf '#!/bin/sh\nprintf "apache-ready\\n"\n' >/tmp/mcp-probe/apache2-foreground
chmod 0755 /tmp/mcp-probe/apache2-foreground
export PATH="/tmp/mcp-probe:$PATH"

MCP_ENABLED="$DISABLED" sh docker/php/entrypoint.sh apache2-foreground >/tmp/disabled
test "$(cat /tmp/disabled)" = apache-ready
test ! -e storage/mcp-oauth

MCP_ENABLED="$ENABLED" sh docker/php/entrypoint.sh apache2-foreground >/tmp/first &
first=$!
MCP_ENABLED="$ENABLED" sh docker/php/entrypoint.sh apache2-foreground >/tmp/second &
second=$!
wait "$first"
wait "$second"
test "$(cat /tmp/first)" = apache-ready
test "$(cat /tmp/second)" = apache-ready
dir=storage/mcp-oauth/managed
hashes="$(sha256sum "$dir/private.pem" "$dir/public.pem" "$dir/encryption.key")"

MCP_ENABLED="$ENABLED" sh docker/php/entrypoint.sh apache2-foreground >/tmp/restart
test "$(cat /tmp/restart)" = apache-ready
test "$hashes" = "$(sha256sum "$dir/private.pem" "$dir/public.pem" "$dir/encryption.key")"
test "$(stat -c %a storage/mcp-oauth | sed 's/.*\(...\)$/\1/')" = 700
test "$(stat -c %a "$dir" | sed 's/.*\(...\)$/\1/')" = 700
for file in "$dir/private.pem" "$dir/public.pem" "$dir/encryption.key"; do
    test "$(stat -c '%U:%a' "$file")" = www-data:600
done
if setpriv --reuid=nobody --regid=grupizo --clear-groups -- test -r "$dir/private.pem"; then
    echo 'Shared storage group can read the private OAuth key.' >&2
    exit 1
fi
MCP_ENABLED="$DISABLED" sh docker/php/entrypoint.sh apache2-foreground >/tmp/disabled-after-install
test "$(cat /tmp/disabled-after-install)" = apache-ready
test "$hashes" = "$(sha256sum "$dir/private.pem" "$dir/public.pem" "$dir/encryption.key")"
test -z "$(find storage/mcp-oauth -maxdepth 1 -name '.pending-*' -print)"
SH
