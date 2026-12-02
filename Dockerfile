FROM php:8.3-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends libcurl4-openssl-dev \
    && docker-php-ext-install curl \
    && a2enmod headers \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html

COPY . /var/www/html
COPY deploy/apache-ports.conf /etc/apache2/ports.conf.template
COPY deploy/apache-vhost.conf /etc/apache2/sites-available/000-default.conf.template
COPY deploy/container-entrypoint.sh /usr/local/bin/kasir-container-entrypoint

RUN printf '%s\n' \
        'expose_php=Off' \
        'display_errors=Off' \
        'log_errors=On' \
        'date.timezone=Asia/Jakarta' \
        'session.use_strict_mode=1' \
    > /usr/local/etc/php/conf.d/zz-kasir-production.ini \
    && rm -rf /var/www/html/deploy \
    && chmod +x /usr/local/bin/kasir-container-entrypoint

ENTRYPOINT ["/usr/local/bin/kasir-container-entrypoint"]
CMD ["apache2-foreground"]
