#!/usr/bin/env bash
set -euo pipefail

repo_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
vhost="$(realpath "${1:-$repo_root/docker/php/apache-vhost.conf}")"
php_image="$(awk '$1 == "FROM" && $2 ~ /^php:/ {print $2; exit}' "$repo_root/docker/php/Dockerfile")"
work_dir="$(mktemp -d)"
network="grupizo-proxy-check-${GITHUB_RUN_ID:-$$}-$RANDOM"
app=
caddy=
edge=
cleanup() {
    for container in "$app" "$caddy" "$edge"; do
        if [[ -n "$container" ]]; then docker rm -f "$container" >/dev/null; fi
    done
    docker network rm "$network" >/dev/null 2>&1 || true
    rm -rf -- "$work_dir"
}
trap cleanup EXIT

# Use the real Laravel HTTP entry points without mounting the host repository or configuration.
chmod 0755 "$work_dir"
mkdir "$work_dir/app"
for dir in app bootstrap config database lang public resources routes storage vendor; do
    cp -a "$repo_root/$dir" "$work_dir/app/"
done
printf '%s\n' 'hidden fixture' > "$work_dir/app/public/.hidden-probe"
cat >> "$work_dir/app/routes/web.php" <<'PHP'

Illuminate\Support\Facades\Route::get('/__proxy_probe', static function (
    Illuminate\Http\Request $request,
    App\Domain\Security\RequestFingerprint $fingerprint
) {
    return response()->json([
        'peer' => $request->server('REMOTE_ADDR'),
        'visitor' => $fingerprint->ip($request),
        'secure' => $request->isSecure(),
    ]);
});
PHP

docker network create --internal "$network" >/dev/null
edge="$(docker run -d --network "$network" --entrypoint /bin/sh "$php_image" -c 'exec sleep 180')"
ip() { docker inspect --format '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$1"; }
edge_ip="$(ip "$edge")"
test -n "$edge_ip"

# Model the trusted cloudflared peer using the isolated container's address.
sed -E "s@^([[:space:]]*trusted_proxies static) .*@\1 $edge_ip/32@" \
    "$repo_root/docker/caddy/Caddyfile" > "$work_dir/Caddyfile"
app="$(docker run -d --network "$network" --network-alias app \
    --mount "type=bind,source=$work_dir/app,target=/var/www/grupizo,readonly" \
    --mount "type=bind,source=$vhost,target=/etc/apache2/sites-available/000-default.conf,readonly" \
    --env APP_ENV=testing --env APP_URL=https://grupizo.test --env MCP_ENABLED=true --env MCP_PATH=/mcp \
    --env APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= \
    --env SESSION_DRIVER=array --env CACHE_STORE=array --env DB_CONNECTION=sqlite --env DB_DATABASE=:memory: \
    --env VIEW_COMPILED_PATH=/tmp --env LOG_CHANNEL=stderr --env GRUPIZO_CONNECTOR_TUNNEL=ws://app:80/ \
    --entrypoint /bin/sh "$php_image" -ec 'a2enmod remoteip rewrite proxy proxy_http proxy_wstunnel >/dev/null; exec apache2-foreground')"
caddy="$(docker run -d --network "$network" --network-alias proxy \
    --mount "type=bind,source=$work_dir/Caddyfile,target=/etc/caddy/Caddyfile,readonly" \
    --env APP_DOMAIN=:80 caddy:2-alpine)"

request() {
    local peer="$1" path="$2"
    shift 2
    docker exec "$peer" curl -fSs --max-time 5 -H 'Host: grupizo.test' "$@" "http://proxy/$path"
}
for ((attempt = 0; attempt < 30; attempt++)); do
    if request "$edge" up >/dev/null 2>&1; then break; fi
    sleep 1
done
if ! request "$edge" up >/dev/null; then
    docker logs "$app"
    docker logs "$caddy"
    exit 1
fi

visitor=203.0.113.42
tunnel_headers=(-H "CF-Connecting-IP: $visitor" -H "X-Forwarded-For: $visitor" -H 'X-Forwarded-Proto: https')
caddy_ip="$(ip "$caddy")"
probe="$(request "$edge" __proxy_probe "${tunnel_headers[@]}")"
echo "Trusted peer probe: $probe"
jq -e --arg peer "$caddy_ip" --arg visitor "$visitor" \
    '.peer == $peer and .visitor == $visitor and .secure == true' <<< "$probe"
location="$(request "$edge" dashboard "${tunnel_headers[@]}" -o /dev/null -w '%{redirect_url}')"
echo "Trusted peer redirect: $location"
test "$location" = 'https://grupizo.test/login'

probe="$(request "$app" __proxy_probe)"
echo "Direct Caddy probe: $probe"
jq -e --arg peer "$caddy_ip" --arg visitor "$(ip "$app")" \
    '.peer == $peer and .visitor == $visitor and .secure == false' <<< "$probe"
location="$(request "$app" dashboard -o /dev/null -w '%{redirect_url}')"
test "$location" = 'http://grupizo.test/login'
request "$edge" '__proxy_probe?token=fixture-credential-never-log' \
    -H 'Referer: https://grupizo.test/reset-password?token=fixture-credential-never-log' >/dev/null
apache_log="$(docker logs "$app" 2>&1)"
if grep -Fq fixture-credential-never-log <<< "$apache_log"; then
    echo 'A credential in the request query or referrer reached the Apache access log.' >&2
    exit 1
fi
grep -Fq "forwarded_for=\"$visitor," <<< "$apache_log"

echo 'Caddy and Apache preserved the trusted peer, visitor IP, and HTTPS redirect; direct HTTP stayed HTTP.'

authorization_metadata="$(request "$edge" .well-known/oauth-authorization-server "${tunnel_headers[@]}")"
jq -e '
    .issuer == "https://grupizo.test"
    and .authorization_endpoint == "https://grupizo.test/oauth/authorize.php"
    and .token_endpoint == "https://grupizo.test/oauth/token.php"
    and .code_challenge_methods_supported == ["S256"]
' <<< "$authorization_metadata"
resource_metadata="$(request "$edge" .well-known/oauth-protected-resource/mcp "${tunnel_headers[@]}")"
jq -e '
    .resource == "https://grupizo.test/mcp"
    and .authorization_servers == ["https://grupizo.test"]
    and .bearer_methods_supported == ["header"]
' <<< "$resource_metadata"

hidden_status="$(docker exec "$edge" curl -sS --max-time 5 -o /dev/null -w '%{http_code}' \
    -H 'Host: grupizo.test' http://proxy/.hidden-probe)"
test "$hidden_status" = 403
echo 'MCP discovery returned both OAuth metadata documents; the hidden file remained forbidden.'
