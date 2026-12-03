FROM composer:2 AS php-dependencies

RUN apk add --no-cache icu-dev \
    && docker-php-ext-install -j"$(nproc)" intl

WORKDIR /build/grupizo
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-autoloader --no-scripts
COPY app ./app
COPY bootstrap ./bootstrap
COPY config ./config
COPY database ./database
COPY routes ./routes
RUN composer dump-autoload --no-dev --no-interaction --classmap-authoritative --no-scripts

FROM php:8.4-apache-bookworm
RUN php -r 'exit(version_compare(PHP_VERSION, "8.4.0", ">=") ? 0 : 1);'

ENV APACHE_DOCUMENT_ROOT=/var/www/grupizo/public \
    REPORT_PDF_PYTHON=/opt/weasyprint/bin/python

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        curl \
        ffmpeg \
        libcurl4-openssl-dev \
        libicu-dev \
        libonig-dev \
        libpng-dev \
        libjpeg62-turbo-dev \
        libwebp-dev \
        libpq-dev \
        libsodium-dev \
        libxml2-dev \
        libzip-dev \
        fonts-dejavu-core \
        libpango-1.0-0 \
        libpangoft2-1.0-0 \
        libharfbuzz-subset0 \
        python3-venv \
    && python3 -m venv /opt/weasyprint \
    && /opt/weasyprint/bin/pip install --no-cache-dir weasyprint==70.0 \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" bcmath curl dom gd intl mbstring pcntl pdo_pgsql pgsql sodium zip \
    && docker-php-ext-enable opcache \
    && a2enmod headers remoteip rewrite proxy proxy_http proxy_wstunnel \
    && groupadd --gid 1000 grupizo \
    && usermod -a -G grupizo www-data \
    && rm -rf /var/lib/apt/lists/*

COPY . /var/www/grupizo
RUN chmod 0755 /var/www/grupizo /var/www/grupizo/artisan \
    && chmod 0644 /var/www/grupizo/composer.json /var/www/grupizo/composer.lock \
    && find /var/www/grupizo/app /var/www/grupizo/bin /var/www/grupizo/bootstrap /var/www/grupizo/config /var/www/grupizo/database /var/www/grupizo/lang /var/www/grupizo/resources /var/www/grupizo/routes /var/www/grupizo/public -type d -exec chmod 0755 {} + \
    && find /var/www/grupizo/app /var/www/grupizo/bin /var/www/grupizo/bootstrap /var/www/grupizo/config /var/www/grupizo/database /var/www/grupizo/lang /var/www/grupizo/resources /var/www/grupizo/routes /var/www/grupizo/public -type f -exec chmod 0644 {} + \
    && chmod 0755 /var/www/grupizo/artisan

COPY --from=php-dependencies /build/grupizo/vendor /var/www/grupizo/vendor
COPY docker/php/apache-vhost.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php/mpm-prefork.conf /etc/apache2/mods-available/mpm_prefork.conf
COPY docker/php/php-production.ini /usr/local/etc/php/conf.d/99-grupizo.ini
COPY docker/php/entrypoint.sh /usr/local/bin/grupizo-entrypoint

RUN chmod 0755 /usr/local/bin/grupizo-entrypoint \
    && mkdir -p /var/www/grupizo/storage /var/www/grupizo/bootstrap/cache \
    && chown -R www-data:grupizo /var/www/grupizo/storage /var/www/grupizo/bootstrap/cache \
    && chmod 2775 /var/www/grupizo/storage /var/www/grupizo/bootstrap/cache

WORKDIR /var/www/grupizo
ENTRYPOINT ["grupizo-entrypoint"]
CMD ["apache2-foreground"]
