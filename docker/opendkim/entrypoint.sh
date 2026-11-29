#!/bin/sh
set -eu
umask 077

fail() { echo "$1" >&2; exit 1; }

[ "${GRUPIZO_OUTBOUND_MAIL_ENABLED:-false}" = true ] || fail 'Outbound mail requires explicit enablement.'
domain="${GRUPIZO_MAIL_DOMAIN:-}"
selector="${GRUPIZO_MAIL_DKIM_SELECTOR:-}"
prefix="${GRUPIZO_MAIL_SUBNET_PREFIX:-}"
for value in "$domain" "$selector" "$prefix"; do
    case "$value" in
        *[!a-z0-9.-]*) fail 'Invalid DKIM configuration.' ;;
    esac
done
[ "${#domain}" -le 253 ] &&
    printf '%s\n' "$domain" | grep -Eq '^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$' &&
    ! printf '%s\n' "$domain" | grep -Eq '(^|\.)example\.|\.(test|invalid|localhost|local|example)$' ||
    fail 'Configure a real signing domain.'
printf '%s\n' "$selector" | grep -Eq '^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$' ||
    fail 'Configure a DKIM selector.'

store=/var/lib/grupizo-dkim
active="$store/active"
private_key="$active/private.pem"
identity() { printf '%s %s\n' "$domain" "$selector"; }
as_signer() { setpriv --reuid=opendkim --regid=opendkim --init-groups -- "$@"; }

check_key() {
    [ -d "$active" ] && [ ! -L "$active" ] &&
        [ -f "$private_key" ] && [ ! -L "$private_key" ] &&
        [ -f "$active/identity" ] && [ ! -L "$active/identity" ] ||
        fail 'DKIM key material is incomplete; restore the signing volume.'
    identity | cmp -s - "$active/identity" ||
        fail 'The configured domain or selector differs from the persistent DKIM identity.'
    [ "$(stat -c '%U:%G:%a' "$active")" = opendkim:opendkim:700 ] &&
        [ "$(stat -c '%U:%G:%a' "$private_key")" = opendkim:opendkim:600 ] ||
        fail 'Unsafe permissions on the DKIM signing key.'
}

if [ "${1:-}" = dns-record ]; then
    check_key
    public_key="$(as_signer openssl rsa -in "$private_key" -passin pass: -pubout -outform DER 2>/dev/null | base64 -w 0)"
    [ -n "$public_key" ] || fail 'Cannot read the DKIM public key.'
    printf '%s._domainkey.%s\nv=DKIM1; k=rsa; p=%s\n' "$selector" "$domain" "$public_key"
    exit 0
fi
[ "$#" -eq 0 ] || fail 'Usage: grupizo-dkim [dns-record]'
printf '%s\n' "$prefix" | grep -Eq '^([0-9]{1,3}\.){2}[0-9]{1,3}$' || fail 'Invalid SMTP network prefix.'

(
    flock -x 9
    if [ ! -e "$active" ] && [ ! -L "$active" ]; then
        staging="$(mktemp -d "$store/.pending.XXXXXX")"
        trap 'rm -rf -- "$staging"' EXIT
        openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:2048 -out "$staging/private.pem" 2>/dev/null ||
            fail 'Cannot generate the DKIM signing key.'
        identity > "$staging/identity"
        chown -R opendkim:opendkim "$staging"
        mv -T "$staging" "$active"
    fi
    check_key
    as_signer openssl rsa -in "$private_key" -passin pass: -check -noout >/dev/null 2>&1 ||
        fail 'The persistent DKIM signing key is invalid.'
) 9>"$store/.lock"

cat > /etc/grupizo-dkim.conf <<EOF
Socket inet:8891
Mode s
Domain $domain
Selector $selector
KeyFile $private_key
InternalHosts csl:$prefix.2,$prefix.3
SenderHeaders From
RequiredHeaders yes
IgnoreMalformedMail no
OversignHeaders From
RemoveOldSignatures yes
RequireSafeKeys yes
Canonicalization relaxed/relaxed
SignatureAlgorithm rsa-sha256
On-InternalError tempfail
On-NoSignature reject
On-Security tempfail
On-SignatureError tempfail
EOF
chown opendkim:opendkim /etc/grupizo-dkim.conf
exec setpriv --reuid=opendkim --regid=opendkim --init-groups -- opendkim -f -x /etc/grupizo-dkim.conf
