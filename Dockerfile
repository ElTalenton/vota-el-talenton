FROM php:8.5-fpm-bookworm AS php-base

ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    COMPOSER_ALLOW_SUPERUSER=1

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
        git \
        libfreetype6-dev \
        libicu-dev \
        libjpeg62-turbo-dev \
        libonig-dev \
        libpng-dev \
        libpq-dev \
        libxml2-dev \
        libzip-dev \
        unzip \
        zip \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" \
        bcmath \
        exif \
        gd \
        intl \
        pcntl \
        pdo \
        pdo_pgsql \
        pgsql \
        zip \
    && apt-get purge -y --auto-remove \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

FROM php-base AS vendor

COPY composer.json composer.lock ./
RUN composer install \
    --no-dev \
    --prefer-dist \
    --no-interaction \
    --no-progress \
    --optimize-autoloader \
    --no-scripts

FROM node:22-bookworm-slim AS frontend

WORKDIR /app

COPY package.json package-lock.json ./
RUN npm ci

COPY resources ./resources
COPY public ./public
COPY vite.config.js ./
COPY --from=vendor /var/www/html/vendor ./vendor
RUN npm run build

FROM php-base AS php-fpm

COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-el-talenton.ini
COPY docker/php/www.conf /usr/local/etc/php-fpm.d/zz-el-talenton.conf
COPY docker/php/entrypoint.sh /usr/local/bin/el-talenton-entrypoint.sh

COPY . .
COPY --from=vendor /var/www/html/vendor ./vendor
COPY --from=frontend /app/public/build ./public/build

RUN mkdir -p \
        bootstrap/cache \
        storage/app \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
    && ln -sfn ../storage/app/public public/storage \
    && chown -R www-data:www-data storage bootstrap/cache \
    && find storage bootstrap/cache -type d -exec chmod 775 {} \; \
    && find storage bootstrap/cache -type f -exec chmod 664 {} \; \
    && composer dump-autoload --no-dev --no-interaction --optimize --no-scripts \
    && chmod +x /usr/local/bin/el-talenton-entrypoint.sh

STOPSIGNAL SIGQUIT

ENTRYPOINT ["/usr/local/bin/el-talenton-entrypoint.sh"]
CMD ["php-fpm"]

FROM nginx:1.27-alpine AS nginx

COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf

WORKDIR /var/www/html
COPY --from=php-fpm /var/www/html/public ./public
# nginx serves public/ directly and never resolves symlinks against a
# storage/ directory it doesn't have, so the public disk's real files
# replace the (here-dangling) public/storage symlink with actual content
# nginx can serve without going through php-fpm. The explicit rm avoids
# relying on how a given Docker engine handles COPY onto an existing
# symlink.
RUN rm -f ./public/storage
COPY --from=php-fpm /var/www/html/storage/app/public ./public/storage
