# PHP version must satisfy composer.json (php >=8.3, config.platform.php 8.3)
FROM php:8.3-cli
RUN apt-get update -y && \
    apt-get install -y libicu-dev git unzip libbz2-1.0 libbz2-dev libssl-dev libzip-dev
RUN docker-php-ext-install bcmath bz2 intl mysqli phar zip pdo_mysql

RUN ln -fs /usr/local/etc/php/php.ini-development /usr/local/etc/php/php.ini

COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

# The source is bind-mounted with a different owner; allow git commands (e.g. `git describe`) on it
RUN git config --global --add safe.directory /app

#RUN rm -rf /var/www/html && ln -fs /app/tests/_data/testapp/www /var/www/html
#COPY app.conf /etc/apache2/sites-available/app.conf

WORKDIR /app

COPY composer.json composer.lock ./
RUN composer install --no-interaction --optimize-autoloader
COPY . .

COPY tests/docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod a+x /usr/local/bin/entrypoint.sh
ENTRYPOINT ["entrypoint.sh"]
