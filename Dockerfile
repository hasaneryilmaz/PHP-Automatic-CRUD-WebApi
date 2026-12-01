FROM php:8.2-apache

RUN docker-php-ext-install pdo pdo_mysql \
    && a2enmod rewrite

WORKDIR /var/www/html

COPY . /var/www/html

RUN mkdir -p /var/www/html/storage/cache /var/www/html/storage/logs /var/www/html/storage/ratelimit \
    && chown -R www-data:www-data /var/www/html/storage

EXPOSE 80
