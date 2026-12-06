# PHP version for the image. 8.5 is the version the app is tested with;
# PHP 8.6 can be tried with: docker compose build --build-arg PHP_VERSION=8.6
ARG PHP_VERSION=8.5

FROM php:${PHP_VERSION}-fpm

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        git curl zip unzip libonig-dev libxml2-dev libzip-dev libicu-dev \
        libpng-dev libjpeg62-turbo-dev libfreetype6-dev libpq-dev mariadb-client netcat-traditional \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install pdo pdo_mysql zip exif pcntl intl gd bcmath \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY .docker/php/local.ini /usr/local/etc/php/conf.d/zz-local.ini

WORKDIR /var/www

# Install dependencies first so this layer is cached when only app code changes.
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts --no-autoloader

# .dockerignore keeps .env, vendor, node_modules and local storage out of the image.
COPY . .

RUN composer dump-autoload --optimize --no-dev \
    && php artisan package:discover --ansi \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R ug+rwX storage bootstrap/cache

USER www-data

EXPOSE 9000
CMD ["php-fpm"]
