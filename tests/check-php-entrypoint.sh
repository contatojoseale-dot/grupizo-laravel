#!/usr/bin/env bash
set -euo pipefail

repo_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
entrypoint="$(realpath "${1:-$repo_root/docker/php/entrypoint.sh}")"
base_image="$(awk '$1 == "FROM" && $2 ~ /^php:/ {print $2; exit}' "$repo_root/docker/php/Dockerfile")"
services="$(docker compose -f "$repo_root/compose.vps.yaml" config --no-env-resolution --no-interpolate --format json)"
jq -e '
    .services
    | .app.stop_signal == "SIGWINCH"
      and ([.migrate, .["queue-worker"], .["email-worker"], .scheduler] | all(.stop_signal == "SIGTERM"))
      and (.["automation-worker"] == null or .["automation-worker"].stop_signal == "SIGTERM")
' <<< "$services" >/dev/null
stop_signal="$(jq -er '.services["email-worker"].stop_signal' <<< "$services")"

container="$(docker create --init --network none --security-opt no-new-privileges \
    --stop-signal "$stop_signal" \
    --mount "type=bind,source=$entrypoint,target=/grupizo-entrypoint,readonly" \
    --env GRUPIZO_ENTRYPOINT_TEST_VALUE=preserved \
    --entrypoint /bin/sh "$base_image" -ec '
        groupadd --gid 1000 grupizo
        usermod -a -G grupizo www-data
        /bin/sh /grupizo-entrypoint php -r '"'"'
            $status = file_get_contents("/proc/self/status");
            $uid = (int) $argv[1];
            exit($uid > 0 && preg_match("/^Uid:\s+$uid\s+$uid\s+$uid\s+$uid$/m", $status) === 1 ? 0 : 1);
        '"'"' -- "$(id -u www-data)"
        exec /bin/sh /grupizo-entrypoint "$@"
    ' bootstrap sh -ec '
        test "$(id -u)" = "$(id -u www-data)"
        test "$(id -g)" = "$(id -g www-data)"
        id -Gn | grep -qw grupizo
        test "$HOME" = /var/www
        test "$SHELL" = /bin/sh
        test "$USER" = www-data
        test "$LOGNAME" = www-data
        test "$GRUPIZO_ENTRYPOINT_TEST_VALUE" = preserved
        trap "echo term-received; exit 0" TERM
        echo ready
        while :; do sleep 1; done
    ')"
trap 'docker rm -f "$container" >/dev/null' EXIT
docker start "$container" >/dev/null

for ((attempt = 0; attempt < 30; attempt++)); do
    if docker logs "$container" 2>&1 | grep -Fxq ready; then
        break
    fi
    if [[ "$(docker inspect --format '{{.State.Running}}' "$container")" != true ]]; then
        break
    fi
    sleep 1
done
if ! docker logs "$container" 2>&1 | grep -Fxq ready; then
    docker logs "$container"
    echo 'Entrypoint probe did not start as www-data with the shared group.' >&2
    exit 1
fi

docker stop --time 8 "$container" >/dev/null
exit_code="$(docker inspect --format '{{.State.ExitCode}}' "$container")"
if [[ "$exit_code" != 0 ]] || ! docker logs "$container" 2>&1 | grep -Fxq term-received; then
    docker logs "$container"
    echo "Entrypoint probe did not handle SIGTERM and exit cleanly (exit $exit_code)." >&2
    exit 1
fi
echo 'PHP ran without root privileges and the shell received SIGTERM and exited cleanly.'
