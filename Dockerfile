FROM php:8.2-apache
RUN apt-get update && apt-get install -y --no-install-recommends git unzip libpq-dev libsqlite3-dev libzip-dev && docker-php-ext-install pdo_pgsql pdo_sqlite bcmath opcache && a2enmod rewrite headers && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e "s!/var/www/html!${APACHE_DOCUMENT_ROOT}!g" /etc/apache2/sites-available/*.conf /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf
WORKDIR /var/www/html
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --prefer-dist --optimize-autoloader
COPY . .
RUN composer dump-autoload --no-dev --optimize && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache && chown -R www-data:www-data storage bootstrap/cache
EXPOSE 80
CMD ["bash", "-lc", "php artisan migrate --force && php artisan orion:bootstrap-admin && apache2-foreground"]
