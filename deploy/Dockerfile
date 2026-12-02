FROM php:8.4-fpm-alpine
RUN docker-php-ext-install opcache
WORKDIR /app
COPY deploy/php.ini /usr/local/etc/php/conf.d/routejet.ini
COPY deploy/fpm.conf /usr/local/etc/php-fpm.d/zz-routejet.conf
