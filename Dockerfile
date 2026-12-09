FROM php:8.2-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev libzip-dev \
    && docker-php-ext-install pdo_pgsql pgsql mysqli zip \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

RUN a2enmod rewrite headers

WORKDIR /var/www/html
COPY . /var/www/html
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh

RUN chown -R www-data:www-data /var/www/html \
    && chmod +x /usr/local/bin/docker-entrypoint.sh \
    && find /var/www/html/uploads -type d -exec chmod 775 {} + \
    && find /var/www/html/uploads -type f -exec chmod 664 {} +

EXPOSE 10000
CMD ["/usr/local/bin/docker-entrypoint.sh"]
