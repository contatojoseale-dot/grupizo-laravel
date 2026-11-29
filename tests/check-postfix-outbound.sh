#!/usr/bin/env bash
set -euo pipefail

name="grupizo-mail-test-${GITHUB_RUN_ID:-$$}-$RANDOM"
server="$name-relay"
sink="$name-sink"
image="$name:local"
cleanup() {
    docker rm -f "$server" "$sink" >/dev/null 2>&1 || true
    docker network rm "$name-submission" "$name-egress" >/dev/null 2>&1 || true
    docker volume rm "$name-spool" >/dev/null 2>&1 || true
    docker image rm "$image" >/dev/null 2>&1 || true
}
trap cleanup EXIT

export POSTGRES_PASSWORD=fixture-postgres REDIS_PASSWORD=fixture-redis REDIS_URL=redis://redis:6379/0
export WHATSAPP_CONNECTOR_API_TOKEN=fixture-api WHATSAPP_CONNECTOR_CALLBACK_TOKEN=fixture-callback
unset GRUPIZO_OUTBOUND_MAIL_ENABLED
for file in compose.yaml compose.vps.yaml; do
    docker compose --env-file .env.example -f "$file" config --no-env-resolution --services |
        grep -Fxq email-worker
    if docker compose --env-file .env.example -f "$file" config --no-env-resolution --services | grep -Fxq grupizo-outbound; then
        echo 'Postfix started in the default Compose profile.' >&2
        exit 1
    fi
    docker compose --env-file .env.example -f "$file" --profile outbound-mail config --no-env-resolution --format json |
        jq -e '
            .networks.mail_submission.internal == true
            and (.services["grupizo-outbound"].ports // []) == []
            and (.services["grupizo-outbound"].volumes | any(.target == "/var/spool/postfix"))
            and ([.services | to_entries[] | select(.value.networks.mail_submission != null) | .key] | sort)
                == ["app","email-worker","grupizo-outbound"]
            and ([.services | to_entries[] | select(.value.networks.mail_egress != null) | .key]) == ["grupizo-outbound"]
        ' >/dev/null
done

docker build -t "$image" docker/postfix
if docker run --rm --network none "$image" >/dev/null 2>&1; then
    echo 'Postfix started without explicit enablement.' >&2
    exit 1
fi
if docker run --rm --network none -e GRUPIZO_OUTBOUND_MAIL_ENABLED=true \
    -e GRUPIZO_MAIL_DOMAIN=example.com -e GRUPIZO_MAIL_HOSTNAME=mail.example.com \
    -e GRUPIZO_MAIL_FROM=noreply@example.com "$image" >/dev/null 2>&1; then
    echo 'Postfix accepted a placeholder domain.' >&2
    exit 1
fi

docker network create --internal --subnet 172.30.249.0/29 "$name-submission" >/dev/null
docker network create --internal --subnet 172.30.250.0/29 "$name-egress" >/dev/null
docker volume create "$name-spool" >/dev/null
docker run -d --name "$server" --network "$name-submission" --ip 172.30.249.4 \
    --security-opt no-new-privileges \
    --mount "type=volume,source=$name-spool,target=/var/spool/postfix" \
    -e GRUPIZO_OUTBOUND_MAIL_ENABLED=true -e GRUPIZO_MAIL_SUBNET_PREFIX=172.30.249 \
    -e GRUPIZO_MAIL_DOMAIN=grupizo-mail-fixture.net -e GRUPIZO_MAIL_HOSTNAME=mail.grupizo-mail-fixture.net \
    -e GRUPIZO_MAIL_FROM=noreply@grupizo-mail-fixture.net "$image" >/dev/null
docker network connect --ip 172.30.250.4 "$name-egress" "$server"

for attempt in {1..30}; do
    if docker exec "$server" postfix status >/dev/null 2>&1; then break; fi
    sleep 1
done
if ! docker exec "$server" postfix status; then docker logs "$server"; exit 1; fi
docker exec "$server" postconf -e 'defer_transports = smtp'
docker exec "$server" postfix reload

docker run --rm -i --network "$name-submission" --ip 172.30.249.5 python:3.11-alpine python - <<'PY'
import smtplib
try:
    with smtplib.SMTP("172.30.249.4", 25, timeout=4) as smtp:
        smtp.ehlo()
        assert smtp.mail("noreply@grupizo-mail-fixture.net")[0] >= 500 or smtp.rcpt("reader@local.test")[0] >= 500
except (smtplib.SMTPConnectError, smtplib.SMTPServerDisconnected) as error:
    if isinstance(error, smtplib.SMTPConnectError):
        assert error.smtp_code >= 500
PY

docker run --rm -i --network "$name-egress" python:3.11-alpine python - <<'PY'
import socket
try:
    connection = socket.create_connection(("172.30.250.4", 25), timeout=3)
except OSError:
    pass
else:
    connection.close()
    raise AssertionError("SMTP is reachable on the egress interface")
PY

docker run --rm -i --network "$name-submission" --ip 172.30.249.3 python:3.11-alpine python - <<'PY'
import smtplib
with smtplib.SMTP("172.30.249.4", 25, timeout=5) as smtp:
    smtp.ehlo()
    assert not smtp.has_extn("auth")
    assert smtp.mail("spoofed@grupizo-mail-fixture.net")[0] >= 500
    smtp.rset()
    assert smtp.sendmail("noreply@grupizo-mail-fixture.net", ["reader@local.test"],
        "Subject: Fixture only\r\n\r\nlocal email capture marker") == {}
PY
queue_id="$(docker exec "$server" postqueue -j | jq -er '.queue_id')"
test -n "$queue_id"
docker restart "$server" >/dev/null
for attempt in {1..30}; do
    if docker exec "$server" postfix status >/dev/null 2>&1; then break; fi
    sleep 1
done
test "$(docker exec "$server" postqueue -j | jq -er '.queue_id')" = "$queue_id"

docker run -d --name "$sink" --network "$name-egress" --ip 172.30.250.3 python:3.11-alpine \
    python -u -m smtpd -n -c DebuggingServer 0.0.0.0:2525 >/dev/null
docker exec "$server" postconf -e 'relayhost = [172.30.250.3]:2525' 'defer_transports ='
docker exec "$server" postfix reload
docker exec "$server" postqueue -f
for attempt in {1..30}; do
    if docker logs "$sink" 2>&1 | grep -Fq 'local email capture marker'; then break; fi
    sleep 1
done
[[ "$(docker logs "$sink" 2>&1 | grep -Fc 'local email capture marker')" == 1 ]]
for attempt in {1..10}; do
    if [[ -z "$(docker exec "$server" postqueue -j)" ]]; then break; fi
    sleep 1
done
test -z "$(docker exec "$server" postqueue -j)"
echo 'Postfix refused untrusted and spoofed submissions, retained its queue and delivered once to the isolated capture.'
