#!/usr/bin/env bash
set -euo pipefail

name="grupizo-mail-test-${GITHUB_RUN_ID:-$$}-$RANDOM"
server="$name-relay"
signer="$name-dkim"
sink="$name-sink"
image="$name:local"
signer_image="$name:dkim"
scratch="$(mktemp -d)"
cleanup() {
    if (( $? != 0 )); then
        docker logs "$server" 2>&1 | tail -40 || true
        docker logs "$signer" 2>&1 | tail -20 || true
        docker logs "$sink" 2>&1 | grep -vE '^(TLSv1\.[23]|cleartext) ' | tail -20 || true
    fi
    docker rm -f "$server" "$signer" "$sink" >/dev/null 2>&1 || true
    docker network rm "$name-submission" "$name-egress" "$name-signing" >/dev/null 2>&1 || true
    docker volume rm "$name-spool" "$name-keys" >/dev/null 2>&1 || true
    docker image rm "$image" "$signer_image" >/dev/null 2>&1 || true
    rm -rf -- "$scratch"
}
trap cleanup EXIT

wait_for_postfix() {
    for attempt in {1..30}; do
        if docker exec "$server" postfix status >/dev/null 2>&1; then return 0; fi
        sleep 1
    done
    docker logs "$server"
    return 1
}

wait_for_capture() {
    for attempt in {1..15}; do
        if docker exec "$sink" python -c '
import socket
with socket.create_connection(("127.0.0.1", 2525), 2) as smtp:
    assert smtp.recv(64).startswith(b"220 ")
' >/dev/null 2>&1; then return 0; fi
        sleep 1
    done
    return 1
}

start_signer() {
    docker run -d --name "$signer" --network "$name-signing" --network-alias grupizo-dkim \
        --security-opt no-new-privileges \
        --mount "type=volume,source=$name-keys,target=/var/lib/grupizo-dkim" \
        -e GRUPIZO_OUTBOUND_MAIL_ENABLED=true -e GRUPIZO_MAIL_SUBNET_PREFIX=172.30.249 \
        -e GRUPIZO_MAIL_DOMAIN=grupizo-mail-fixture.net \
        -e GRUPIZO_MAIL_DKIM_SELECTOR=fixture "$signer_image" >/dev/null
    for attempt in {1..30}; do
        if docker exec "$signer" sh -c 'kill -0 1 && test "$(cat /proc/1/comm)" = opendkim' 2>/dev/null &&
            docker run --rm --network "$name-signing" python:3.11-alpine \
                python -c 'import socket; socket.create_connection(("grupizo-dkim", 8891), 3).close()' >/dev/null 2>&1; then
            return 0
        fi
        sleep 1
    done
    docker logs "$signer"
    return 1
}

submit_fixture() {
    docker run --rm -i --network "$name-submission" --ip 172.30.249.3 python:3.11-alpine python - "$1" <<'PY'
import smtplib
import sys
from email.message import EmailMessage
from email.utils import formatdate

scenario = sys.argv[1]
sender = "noreply@grupizo-mail-fixture.net"
recipient = "reader@local.test"
message = EmailMessage()
message["From"] = f'"Fixture, local" <{sender}>'
message["To"] = recipient
message["Date"] = formatdate(usegmt=True)
message["Subject"] = f"Fixture only: {scenario}"
message.set_content("local email capture marker")

with smtplib.SMTP("172.30.249.4", 25, timeout=12) as smtp:
    smtp.ehlo()
    assert not smtp.has_extn("auth")
    if scenario == "first":
        assert smtp.mail("spoofed@grupizo-mail-fixture.net")[0] >= 500
        smtp.rset()
        mismatched = message.as_bytes().replace(sender.encode(), b"foreign@other.test")
        missing_from = message.as_bytes().split(b"\n", 1)[1]
        duplicate_from = message.as_bytes().split(b"\n", 1)[0] + b"\n" + message.as_bytes()
        for invalid in (mismatched, missing_from, duplicate_from):
            try:
                smtp.sendmail(sender, [recipient], invalid)
            except smtplib.SMTPResponseException as error:
                assert 500 <= error.smtp_code < 600, error
            else:
                raise AssertionError("Accepted invalid From")
    try:
        assert smtp.send_message(message, from_addr=sender, to_addrs=[recipient]) == {}
    except smtplib.SMTPResponseException as error:
        assert scenario == "signer-down" and 400 <= error.smtp_code < 500, error
    else:
        assert scenario != "signer-down", "Accepted mail while signing was unavailable"
PY
}

export POSTGRES_PASSWORD=fixture-postgres REDIS_PASSWORD=fixture-redis REDIS_URL=redis://redis:6379/0
export WHATSAPP_CONNECTOR_API_TOKEN=fixture-api WHATSAPP_CONNECTOR_CALLBACK_TOKEN=fixture-callback
unset GRUPIZO_OUTBOUND_MAIL_ENABLED
for file in compose.yaml compose.vps.yaml; do
    docker compose --env-file .env.example -f "$file" config --no-env-resolution --services |
        grep -Fxq email-worker
    if docker compose --env-file .env.example -f "$file" config --no-env-resolution --services | grep -Eq '^grupizo-(outbound|dkim)$'; then
        echo 'Outbound mail service found in the default Compose profile.' >&2
        exit 1
    fi
    docker compose --env-file .env.example -f "$file" --profile outbound-mail config --no-env-resolution --format json |
        jq -e '
            .networks.mail_submission.internal == true
            and .networks.mail_signing.internal == true
            and (.services["grupizo-outbound"].ports // []) == []
            and (.services["grupizo-dkim"].ports // []) == []
            and (.services["grupizo-outbound"].volumes | any(.source == "postfix_signed_spool" and .target == "/var/spool/postfix"))
            and (.services["grupizo-dkim"].volumes | any(.source == "postfix_dkim" and .target == "/var/lib/grupizo-dkim"))
            and (.services["grupizo-outbound"].volumes | all(.source != "postfix_dkim"))
            and (.services["grupizo-dkim"].networks | keys) == ["mail_signing"]
            and (.services["grupizo-outbound"].depends_on["grupizo-dkim"].required)
            and ([.services | to_entries[] | select(.value.networks.mail_submission != null) | .key] | sort)
                == ["app","email-worker","grupizo-outbound"]
            and ([.services | to_entries[] | select(.value.networks.mail_signing != null) | .key] | sort)
                == ["grupizo-dkim","grupizo-outbound"]
            and ([.services | to_entries[] | select(.value.networks.mail_egress != null) | .key]) == ["grupizo-outbound"]
        ' >/dev/null
done

docker build -t "$image" docker/postfix
docker build -t "$signer_image" docker/opendkim
if docker run --rm --network none "$image" >/dev/null 2>&1; then
    echo 'Postfix started without explicit enablement.' >&2
    exit 1
fi
if docker run --rm --network none -e GRUPIZO_OUTBOUND_MAIL_ENABLED=true \
    -e GRUPIZO_MAIL_DOMAIN=example.com -e GRUPIZO_MAIL_HOSTNAME=mail.example.com \
    -e GRUPIZO_MAIL_FROM=noreply@example.com -e GRUPIZO_MAIL_DKIM_SELECTOR=fixture "$image" >/dev/null 2>&1; then
    echo 'Postfix accepted a placeholder domain.' >&2
    exit 1
fi
if docker run --rm --network none "$signer_image" >/dev/null 2>&1; then
    echo 'OpenDKIM started without explicit enablement.' >&2
    exit 1
fi

docker network create --internal --subnet 172.30.249.0/29 "$name-submission" >/dev/null
docker network create --internal --subnet 172.30.250.0/29 "$name-egress" >/dev/null
docker network create --internal "$name-signing" >/dev/null
docker volume create "$name-spool" >/dev/null
docker volume create "$name-keys" >/dev/null
start_signer
docker exec "$signer" grupizo-dkim dns-record > "$scratch/dns-record"
test "$(docker exec "$signer" stat -c '%U %a' /var/lib/grupizo-dkim/active/private.pem)" = 'opendkim 600'
if docker exec -e GRUPIZO_MAIL_DKIM_SELECTOR=changed "$signer" grupizo-dkim dns-record >/dev/null 2>&1; then
    echo 'OpenDKIM reported the current key under a different selector.' >&2
    exit 1
fi

docker run -d --name "$server" --network "$name-submission" --ip 172.30.249.4 \
    --security-opt no-new-privileges \
    --mount "type=volume,source=$name-spool,target=/var/spool/postfix" \
    -e GRUPIZO_OUTBOUND_MAIL_ENABLED=true -e GRUPIZO_MAIL_SUBNET_PREFIX=172.30.249 \
    -e GRUPIZO_MAIL_DOMAIN=grupizo-mail-fixture.net -e GRUPIZO_MAIL_HOSTNAME=mail.grupizo-mail-fixture.net \
    -e GRUPIZO_MAIL_DKIM_SELECTOR=fixture \
    -e GRUPIZO_MAIL_FROM=noreply@grupizo-mail-fixture.net "$image" >/dev/null
docker network connect --ip 172.30.250.4 "$name-egress" "$server"
docker network connect "$name-signing" "$server"

wait_for_postfix
test -z "$(docker exec "$server" postconf -h authorized_submit_users)"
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

submit_fixture first
queue_id="$(docker exec "$server" postqueue -j | jq -er '.queue_id')"
docker rm -f "$signer" >/dev/null
submit_fixture signer-down
test "$(docker exec "$server" postqueue -j | jq -er '.queue_id')" = "$queue_id"

docker restart "$server" >/dev/null
wait_for_postfix
test "$(docker exec "$server" postqueue -j | jq -er '.queue_id')" = "$queue_id"
start_signer
docker exec "$signer" grupizo-dkim dns-record | cmp -s "$scratch/dns-record" -
submit_fixture recovered

capture_mount="type=bind,source=$(pwd)/tests/smtp_capture.py,target=/capture.py,readonly"
docker run -d --name "$sink" --network "$name-egress" --ip 172.30.250.3 \
    --mount "$capture_mount" python:3.11-alpine python -u /capture.py >/dev/null
wait_for_capture
docker exec "$server" postconf -e 'relayhost = [172.30.250.3]:2525' 'defer_transports ='
docker exec "$server" postfix reload
docker exec "$server" postqueue -f
for attempt in {1..30}; do
    if docker exec "$server" postqueue -j | jq -se '
        length == 2 and all(.[]; (.recipients[0].delay_reason // "") | contains("TLS is required"))
    ' >/dev/null; then break; fi
    sleep 1
done
docker exec "$server" postqueue -j | jq -se '
    length == 2 and all(.[]; (.recipients[0].delay_reason // "") | contains("TLS is required"))
' >/dev/null
test -z "$(docker logs "$sink" 2>&1)"
docker rm -f "$sink" >/dev/null

openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=isolated-capture' \
    -keyout "$scratch/capture.key" -out "$scratch/capture.pem" >/dev/null 2>&1
docker run -d --name "$sink" --network "$name-egress" --ip 172.30.250.3 \
    --mount "$capture_mount" --mount "type=bind,source=$scratch,target=/fixture,readonly" \
    python:3.11-alpine python -u /capture.py /fixture/capture.pem /fixture/capture.key >/dev/null
wait_for_capture
docker exec "$server" postfix reload
docker exec "$server" postqueue -f
for attempt in {1..30}; do
    if [[ -z "$(docker exec "$server" postqueue -j)" ]] &&
        [[ "$(docker logs "$sink" 2>&1 | grep -c '^TLS' || true)" == 2 ]]; then break; fi
    sleep 1
done
test -z "$(docker exec "$server" postqueue -j)"
docker logs "$sink" > "$scratch/captured"
"${PYTHON_DKIM:-/usr/bin/python3}" - "$scratch" <<'PY'
import base64
import dkim
from email import policy
from email.parser import BytesParser
from pathlib import Path
import sys

scratch = Path(sys.argv[1])
name, txt = (scratch / "dns-record").read_bytes().splitlines()
assert name == b"fixture._domainkey.grupizo-mail-fixture.net"
assert txt.startswith(b"v=DKIM1; k=rsa; p=")
assert len(base64.b64decode(txt.split(b"p=", 1)[1], validate=True)) > 256

def dns_lookup(asked, timeout):
    assert asked == name + b".", asked
    return txt

subjects = []
for line in (scratch / "captured").read_bytes().splitlines():
    protocol, encoded = line.split()
    assert protocol in (b"TLSv1.2", b"TLSv1.3"), protocol
    raw = base64.b64decode(encoded, validate=True)
    message = BytesParser(policy=policy.default).parsebytes(raw)
    assert message["From"].addresses[0].domain == "grupizo-mail-fixture.net"
    assert len(message.get_all("DKIM-Signature")) == 1
    assert dkim.verify(raw, dnsfunc=dns_lookup), "Signature did not verify with the exported TXT"
    assert not dkim.verify(raw.replace(b"local email capture marker", b"edited"), dnsfunc=dns_lookup)
    subjects.append(str(message["Subject"]))
assert sorted(subjects) == ["Fixture only: first", "Fixture only: recovered"], subjects
PY
echo 'Postfix deferred without DKIM or TLS, retained its queue and delivered both signed fixtures once over TLS.'
