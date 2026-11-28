FROM composer:2 AS php-dependencies

WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader

FROM php:8.2-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libcurl4-openssl-dev \
        libonig-dev \
        libpq-dev \
        libxml2-dev \
        libzip-dev \
        nodejs \
        npm \
    && docker-php-ext-install curl dom mbstring pdo_pgsql zip \
    && php -r 'foreach (["PDO", "curl", "dom", "fileinfo", "mbstring", "openssl", "pdo_pgsql", "zip"] as $extension) { if (!extension_loaded($extension)) { fwrite(STDERR, "Missing PHP extension: " . $extension . PHP_EOL); exit(1); } } if (!function_exists("proc_open")) { fwrite(STDERR, "Missing PHP function: proc_open" . PHP_EOL); exit(1); }' \
    && a2enmod headers rewrite \
    && rm -rf /var/lib/apt/lists/*

COPY docker/apache-security.conf /etc/apache2/conf-available/enrollment-security.conf
COPY docker/php-production.ini /usr/local/etc/php/conf.d/zz-enrollment.ini
RUN a2enconf enrollment-security
COPY docker/start-apache.sh /usr/local/bin/start-apache
RUN chmod 755 /usr/local/bin/start-apache

WORKDIR /var/www/html
COPY . /var/www/html
COPY --from=php-dependencies /app/vendor /var/www/html/vendor

RUN cd /var/www/html/ocr \
    && npm ci --omit=dev \
    && test -f /var/www/html/ocr/run_ocr.mjs \
    && test -f /var/www/html/ocr/paddleocr_connectivity.php \
    && test -f /var/www/html/ocr/paddleocr_connectivity_probe.mjs \
    && test -f /var/www/html/config/paddleocr_connectivity.php

ENV APP_ENV=production \
    PORT=10000 \
    NODE_BINARY=/usr/bin/node

EXPOSE 10000

CMD ["/usr/local/bin/start-apache"]
