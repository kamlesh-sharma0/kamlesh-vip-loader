# KAMLESH VIP PANEL on loader service (no Telegram bot)
FROM php:8.3-apache

ENV APACHE_DOCUMENT_ROOT=/var/www/html/public

RUN apt-get update \
 && apt-get install -y --no-install-recommends libpq-dev libicu-dev libonig-dev libzip-dev unzip \
 && docker-php-ext-install pdo_pgsql pgsql mbstring zip intl \
 && a2enmod rewrite headers \
 && sed -ri 's!/var/www/html!/var/www/html/public!g' /etc/apache2/sites-available/*.conf \
 && sed -ri 's!<Directory /var/www/>!<Directory /var/www/html/public>!g' /etc/apache2/apache2.conf \
 && sed -ri 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf \
 && echo 'ServerName localhost' >> /etc/apache2/apache2.conf \
 && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html
COPY . /var/www/html/
RUN mkdir -p /var/www/html/writable/logs /var/www/html/writable/session \
            /var/www/html/writable/cache /var/www/html/writable/debugbar \
 && chown -R www-data:www-data /var/www/html/writable
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
COPY docker/render-env.php /usr/local/bin/render-env.php
RUN chmod +x /usr/local/bin/entrypoint.sh

EXPOSE 10000
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
