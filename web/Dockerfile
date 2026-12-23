# syntax=docker/dockerfile:1
# ==============================================================================
# Next-Gen AI OPAC — Production PHP 8.2-FPM Image
# ==============================================================================
FROM composer:2 AS composer_bin

FROM php:8.2-fpm-bookworm

ENV TZ=Asia/Bangkok \
    COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_NO_INTERACTION=1

# Install system libraries required for pdo_mysql, ldap, curl, mbstring, openssl, and healthchecks
RUN apt-get update && apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
        libcurl4-openssl-dev \
        libfcgi-bin \
        libldap2-dev \
        libonig-dev \
        libssl-dev \
        tzdata \
        unzip \
    && docker-php-ext-configure ldap --with-libdir=lib/$(dpkg-architecture -qDEB_HOST_MULTIARCH)/ \
    && docker-php-ext-install -j"$(nproc)" \
        curl \
        ldap \
        mbstring \
        opcache \
        pdo_mysql \
    && php -m | grep -qiE '^openssl$' \
    && rm -rf /var/lib/apt/lists/*

# Copy Composer binary for generating optimized PSR-4 autoloader
COPY --from=composer_bin /usr/bin/composer /usr/bin/composer

# Production PHP security & performance hardening
RUN cp /usr/local/etc/php/php.ini-production /usr/local/etc/php/php.ini \
    && cat <<'EOF' > /usr/local/etc/php/conf.d/99-opac-production.ini
; Next-Gen AI OPAC — Production PHP Security & Performance Hardening
expose_php = Off
display_errors = Off
display_startup_errors = Off
log_errors = On
error_log = /proc/self/fd/2
error_reporting = E_ALL & ~E_DEPRECATED & ~E_STRICT

date.timezone = Asia/Bangkok
default_charset = "UTF-8"

; Support MARC 21 (.mrc) uploads up to 100 MB
upload_max_filesize = 100M
post_max_size = 110M
memory_limit = 256M
max_execution_time = 120
max_input_time = 120
max_file_uploads = 5

; Hardened session & execution settings
allow_url_include = Off
session.use_strict_mode = 1
session.use_only_cookies = 1
session.cookie_httponly = 1
session.cookie_secure = 1
session.cookie_samesite = Lax
disable_functions = exec,passthru,shell_exec,system,proc_open,popen,show_source

; OPcache production tuning
opcache.enable = 1
opcache.enable_cli = 0
opcache.memory_consumption = 128
opcache.interned_strings_buffer = 16
opcache.max_accelerated_files = 10000
opcache.validate_timestamps = 0
opcache.save_comments = 1
EOF

# PHP-FPM pool tuning: preserve Docker env vars and enable local ping healthcheck
RUN cat <<'EOF' > /usr/local/etc/php-fpm.d/zz-opac-pool.conf
[www]
clear_env = no
pm = dynamic
pm.max_children = 25
pm.start_servers = 4
pm.min_spare_servers = 2
pm.max_spare_servers = 8
pm.max_requests = 500
ping.path = /fpm-ping
ping.response = pong
catch_workers_output = yes
decorate_workers_output = no
EOF

WORKDIR /var/www/html

# Copy Composer manifest first for layer caching
COPY composer.json /var/www/html/composer.json

# Copy application source, views, and public entrypoint
COPY src /var/www/html/src
COPY views /var/www/html/views
COPY public /var/www/html/public

# Build optimized production PSR-4 autoloader (no dev dependencies)
RUN composer install --no-dev --optimize-autoloader --classmap-authoritative --no-scripts \
    && rm -f /usr/bin/composer

# Prepare non-executable storage and shared MARC upload directories owned by www-data
RUN mkdir -p /var/www/html/storage/uploads/marc /var/www/html/storage/ratelimit /shared/uploads/marc \
    && chown -R root:www-data /var/www/html \
    && chmod -R u=rwX,g=rX,o= /var/www/html \
    && chown -R www-data:www-data /var/www/html/storage /shared/uploads/marc \
    && chmod -R 0750 /var/www/html/storage /shared/uploads/marc

# Run PHP-FPM strictly as non-root www-data
USER www-data

EXPOSE 9000

HEALTHCHECK --interval=30s --timeout=5s --start-period=15s --retries=3 \
    CMD SCRIPT_NAME=/fpm-ping SCRIPT_FILENAME=/fpm-ping REQUEST_METHOD=GET cgi-fcgi -bind -connect 127.0.0.1:9000 | grep -q pong || exit 1

CMD ["php-fpm", "-F"]
