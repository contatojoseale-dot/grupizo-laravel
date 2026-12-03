#!/usr/bin/env bash
set -euo pipefail

for file in compose.yaml compose.vps.yaml; do
    GRUPIZO_OUTBOUND_MAIL_ENABLED=true COMPOSE_PROFILES=outbound-mail \
        POSTGRES_PASSWORD=fixture REDIS_PASSWORD=fixture REDIS_URL=redis://redis:6379 \
        WHATSAPP_CONNECTOR_API_TOKEN=isolated-fixture-token-for-ci \
        docker compose -f "$file" config --no-env-resolution --format json |
        jq -e '
            .services.app != null and .services["automation-worker"] != null
            and (.services | (has("email-worker") or has("grupizo-outbound") or has("grupizo-dkim")) | not)
            and ((.networks // {}) | (has("mail_submission") or has("mail_egress") or has("mail_signing")) | not)
            and ((.volumes // {}) | (has("postfix_signed_spool") or has("postfix_dkim")) | not)
            and ((.services.app.environment // {}) | has("GRUPIZO_OUTBOUND_MAIL_ENABLED") | not)
        ' >/dev/null
done
