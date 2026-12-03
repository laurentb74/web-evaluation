# Image PHP 8.3-FPM Alpine pour "site WEB d'éval"
# Inclut SQLite (pdo_sqlite), Intl (Normalizer pour accents UTF-8), Zip (ZipArchive), mbstring et OPcache
FROM php:8.3-fpm-alpine

# Dépendances système (runtime + compilation temporaire)
RUN set -eux; \
    apk add --no-cache \
        icu-libs \
        icu-data-full \
        libzip \
        sqlite-libs \
        tzdata; \
    apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS \
        icu-dev \
        libzip-dev \
        sqlite-dev; \
    if ! php -m | grep -qi '^intl$'; then \
        docker-php-ext-install -j"$(nproc)" intl; \
    fi; \
    if ! php -m | grep -qi '^pdo_sqlite$'; then \
        docker-php-ext-install -j"$(nproc)" pdo_sqlite; \
    fi; \
    if ! php -m | grep -qi '^zip$'; then \
        docker-php-ext-install -j"$(nproc)" zip; \
    fi; \
    if ! php -m | grep -qi '^opcache$'; then \
        docker-php-ext-install -j"$(nproc)" opcache; \
    fi; \
    apk del --no-network .build-deps

# Configuration PHP sécurisée et optimisée pour les évaluations en classe
RUN printf '%s\n' \
    'expose_php = Off' \
    'display_errors = Off' \
    'log_errors = On' \
    'upload_max_filesize = 10M' \
    'post_max_size = 32M' \
    'max_file_uploads = 100' \
    'max_execution_time = 30' \
    'memory_limit = 128M' \
    'session.use_strict_mode = 1' \
    'session.cookie_httponly = 1' \
    'session.cookie_samesite = Lax' \
    'opcache.enable = 1' \
    'opcache.memory_consumption = 64' \
    'opcache.validate_timestamps = 1' \
    'opcache.revalidate_freq = 2' \
    > /usr/local/etc/php/conf.d/app.ini

WORKDIR /var/www/html

# Entrypoint minimaliste (écrit en LF directement pour éviter tout souci Windows CRLF)
# Garantit que le volume persistant /var/www/html/data est accessible en écriture par www-data (UID 82)
RUN printf '#!/bin/sh\nset -e\nmkdir -p /var/www/html/data/imports /var/www/html/data/images\nchown -R www-data:www-data /var/www/html/data\nchmod -R 775 /var/www/html/data\nexec docker-php-entrypoint "$@"\n' \
    > /usr/local/bin/app-entrypoint.sh \
    && chmod +x /usr/local/bin/app-entrypoint.sh

ENTRYPOINT ["/usr/local/bin/app-entrypoint.sh"]
CMD ["php-fpm"]
