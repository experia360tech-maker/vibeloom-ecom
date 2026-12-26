FROM php:8.4-apache-bookworm

RUN apt-get update && apt-get install -y --no-install-recommends \
    ca-certificates libjpeg62-turbo-dev libpng-dev libwebp-dev unzip \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install gd pdo_mysql opcache \
    && php -r 'exit(function_exists("imagewebp") && function_exists("imagecreatefromwebp") ? 0 : 1);' \
    && rm -rf /var/lib/apt/lists/* \
    && a2enmod rewrite \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf 'upload_max_filesize=16M\npost_max_size=32M\n' > "$PHP_INI_DIR/conf.d/uploads.ini" \
    && printf '%s\n' '<VirtualHost *:${PORT}>' 'DocumentRoot /var/www/html/public' \
        'SetEnv HTTPS on' '<Directory /var/www/html/public>' 'AllowOverride All' \
        'Require all granted' '</Directory>' '</VirtualHost>' > /etc/apache2/sites-available/000-default.conf \
    && echo 'Listen ${PORT}' > /etc/apache2/ports.conf

ENV PORT=10000
WORKDIR /var/www/html
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY . .
RUN mkdir -p bootstrap/cache storage/framework/cache/data storage/framework/sessions \
        storage/framework/views storage/logs storage/app/public storage/app/private \
    && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader \
    && chown -R www-data:www-data storage bootstrap/cache \
    && apache2ctl configtest

EXPOSE 10000
CMD ["sh", "start.sh"]
