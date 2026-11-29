#!/bin/sh
set -eu

storage_root=/var/www/grupizo/storage
cache_root=/var/www/grupizo/bootstrap/cache

mkdir -p \
    "$cache_root" \
    "$storage_root/app/private" \
    "$storage_root/app/public" \
    "$storage_root/framework/cache/data" \
    "$storage_root/framework/cache/locks" \
    "$storage_root/framework/sessions" \
    "$storage_root/framework/testing" \
    "$storage_root/framework/views" \
    "$storage_root/logs" \
    "$storage_root/automation-webhooks" \
    "$storage_root/campaign-community-uploads" \
    "$storage_root/campaign-group-uploads" \
    "$storage_root/campaign-images" \
    "$storage_root/campaign-message-uploads" \
    "$storage_root/campaign-voice-note-uploads" \
    "$storage_root/email-assets" \
    "$storage_root/mail" \
    "$storage_root/profile-images" \
    "$storage_root/reports" \
    "$storage_root/runtime" \
    "$storage_root/security" \
    "$storage_root/whatsapp-auth" \
    "$storage_root/whatsapp-broadcasts" \
    "$storage_root/whatsapp-profile-cache" \
    "$storage_root/whatsapp-profile-uploads"

# Keep MCP material outside the permission sweep for the shared WhatsApp group.
oauth_root="$storage_root/mcp-oauth"
find "$storage_root" -path "$oauth_root" -prune -o ! -type l -exec chown www-data:grupizo {} +
find "$storage_root" -path "$oauth_root" -prune -o ! -type l -exec chmod ug+rwX {} +
find "$storage_root" -path "$oauth_root" -prune -o -type d -exec chmod g+s {} +
chown -R www-data:grupizo "$cache_root"
chmod -R ug+rwX "$cache_root"
find "$cache_root" -type d -exec chmod g+s {} +

if [ "${1:-}" = "apache2-foreground" ]; then
    setpriv --reuid=www-data --regid=www-data --init-groups -- php /var/www/grupizo/artisan grupizo:provision-mcp-oauth --no-interaction
    php /var/www/grupizo/artisan grupizo:render-apache-host > /etc/apache2/conf-enabled/grupizo-host.conf
    exec "$@"
fi

if [ "${1:-}" = "php" ] || [ "${1:-}" = "sh" ]; then
    # Replace the privilege-switching process so PHP or sh receives the container stop signal.
    export HOME=/var/www SHELL=/bin/sh USER=www-data LOGNAME=www-data
    exec setpriv --reuid=www-data --regid=www-data --init-groups -- "$@"
fi

exec "$@"
