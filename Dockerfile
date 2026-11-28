# DOCheck! on Render (PHP 8.3 + Apache). Render has no native PHP runtime, so it runs this Docker image.
FROM php:8.3-apache

# Install both database drivers: SQLite remains available for local development,
# while Render production uses PostgreSQL through PDO.
RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev libsqlite3-dev libonig-dev libcurl4-openssl-dev \
 && docker-php-ext-install pdo_pgsql pdo_sqlite mbstring curl \
 && rm -rf /var/lib/apt/lists/* \
 && php -m | grep -i -E '^(pdo_pgsql|pdo_sqlite|openssl|mbstring|curl)$' | sort | tr '\n' ' ' \
 && [ "$(php -m | grep -i -c -E '^(pdo_pgsql|pdo_sqlite|openssl|mbstring|curl)$')" -ge 5 ]

RUN a2enmod rewrite headers \
 && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/docheck.ini /usr/local/etc/php/conf.d/docheck.ini
COPY docker/apache.conf /etc/apache2/conf-available/docheck.conf
RUN a2enconf docheck \
 && sed -ri 's!Listen 80!Listen ${PORT}!' /etc/apache2/ports.conf \
 && sed -ri 's!<VirtualHost \*:80>!<VirtualHost *:${PORT}>!' /etc/apache2/sites-available/000-default.conf \
 && sed -ri 's!DocumentRoot /var/www/html!DocumentRoot /var/www/app/public_html!' /etc/apache2/sites-available/000-default.conf

WORKDIR /var/www/app
COPY public_html ./public_html
COPY private ./private
RUN rm -f private/.env private/database/*.sqlite* \
 && chown -R root:root /var/www/app && chmod -R go-w /var/www/app \
 && mkdir -p /var/data && chown www-data:www-data /var/data

COPY docker/entrypoint.sh /usr/local/bin/docheck-entrypoint
RUN chmod +x /usr/local/bin/docheck-entrypoint
ENV PORT=10000 DOCK_DATA_DIR=/var/data
EXPOSE 10000
ENTRYPOINT ["docheck-entrypoint"]
