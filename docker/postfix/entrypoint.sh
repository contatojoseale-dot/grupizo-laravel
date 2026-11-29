#!/bin/sh
set -eu

fail() { echo "$1" >&2; exit 1; }

[ "${GRUPIZO_OUTBOUND_MAIL_ENABLED:-false}" = true ] || fail 'Outbound mail requires explicit enablement.'
domain="${GRUPIZO_MAIL_DOMAIN:-}"
hostname="${GRUPIZO_MAIL_HOSTNAME:-}"
sender="${GRUPIZO_MAIL_FROM:-}"
prefix="${GRUPIZO_MAIL_SUBNET_PREFIX:-}"
valid_domain() {
    printf '%s\n' "$1" | grep -Eq '^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$' &&
        ! printf '%s\n' "$1" | grep -Eq '(^|\.)example\.|\.(test|invalid|localhost|local|example)$'
}
valid_domain "$domain" && valid_domain "$hostname" || fail 'Configure a real mail domain and SMTP hostname.'
case "$hostname" in
    *."$domain") ;;
    *) fail 'The SMTP hostname must belong to the configured domain.' ;;
esac
case "$sender" in
    *@"$domain") ;;
    *) fail 'The envelope sender must belong to the configured domain.' ;;
esac
printf '%s\n' "${sender%@*}" | grep -Eq '^[a-z0-9][a-z0-9_.+-]{0,63}$' || fail 'Invalid envelope sender.'
# These values enter Postfix configuration. Reject multi-line values before use.
for value in "$domain" "$hostname" "$sender" "$prefix"; do
    case "$value" in
        *[!a-z0-9.@_+-]*) fail 'Invalid outbound mail configuration.' ;;
    esac
    [ "${#value}" -le 253 ] || fail 'Invalid outbound mail configuration.'
done
printf '%s\n' "$prefix" | grep -Eq '^([0-9]{1,3}\.){2}[0-9]{1,3}$' || fail 'Invalid SMTP network prefix.'

# Listen only on the isolated submission NIC; outbound SMTP keeps the egress route.
awk '$2 != "inet"' /usr/local/share/grupizo-postfix-master.cf > /etc/postfix/master.cf
printf '%s:25 inet n - n - - smtpd\n' "$prefix.4" >> /etc/postfix/master.cf
printf '%s OK\n' "$sender" > /etc/postfix/grupizo_sender
postmap /etc/postfix/grupizo_sender

postconf -e \
    "myhostname = $hostname" "mydomain = $domain" "myorigin = $domain" \
    "mynetworks = $prefix.2/32 $prefix.3/32" \
    'inet_protocols = ipv4' 'inet_interfaces = all' \
    'mydestination =' 'relay_domains =' 'relayhost =' 'recipient_delimiter =' \
    'local_transport = error:local delivery disabled' \
    'smtpd_sasl_auth_enable = no' 'smtpd_tls_security_level = none' \
    'smtpd_delay_reject = no' 'smtpd_client_restrictions = permit_mynetworks, reject' \
    'smtpd_sender_restrictions = check_sender_access hash:/etc/postfix/grupizo_sender, reject' \
    'smtpd_relay_restrictions = permit_mynetworks, reject' \
    'smtp_tls_security_level = may' 'smtp_tls_CAfile = /etc/ssl/certs/ca-certificates.crt' \
    'disable_vrfy_command = yes' 'biff = no' 'notify_classes =' \
    'maximal_queue_lifetime = 1h' 'bounce_queue_lifetime = 1h' 'bounce_size_limit = 1' \
    'maillog_file = /dev/stdout'
postconf -F 'smtp/unix/chroot=n' 'relay/unix/chroot=n'
postfix check
exec postfix start-fg
