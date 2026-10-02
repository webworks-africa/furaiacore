ARG PHP_IMAGE
ARG COMPOSER_IMAGE
FROM ${COMPOSER_IMAGE} AS composer_bin
FROM ${PHP_IMAGE} AS base
RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev libonig-dev libzip-dev libicu-dev ca-certificates curl coreutils \
    && docker-php-ext-install -j2 pdo_pgsql bcmath pcntl posix mbstring zip intl opcache \
    && pecl install redis-6.3.0 && docker-php-ext-enable redis \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*
# The CA bundle is a build input downloaded and verified before building.
COPY infrastructure/container/rds-global-bundle.pem /etc/ssl/certs/rds-global-bundle.pem
FROM base AS dependencies
COPY --from=composer_bin /usr/bin/composer /usr/local/bin/composer
WORKDIR /var/www/html
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist \
    && composer check-platform-reqs --no-dev
COPY . .
RUN composer dump-autoload --no-dev --optimize --no-scripts
FROM base AS runtime
WORKDIR /var/www/html
COPY --from=dependencies /var/www/html /var/www/html
COPY infrastructure/container/apache.conf /etc/apache2/sites-available/000-default.conf
RUN sed -i 's/Listen 80/Listen 8080/' /etc/apache2/ports.conf \
    && groupadd --gid 1000 furaia && useradd --uid 1000 --gid 1000 --no-create-home furaia \
    && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache /var/run/apache2 /var/lock/apache2 \
    && chown -R 1000:1000 storage bootstrap/cache /var/run/apache2 /var/lock/apache2 \
    && mkdir -p /var/run/furaia-staff-keys \
    && chown 1000:1000 /var/run/furaia-staff-keys \
    && chmod 700 /var/run/furaia-staff-keys \
    && chmod 755 infrastructure/container/entrypoint.sh infrastructure/container/staff-keys.sh
ENV APACHE_RUN_USER=furaia APACHE_RUN_GROUP=furaia
VOLUME ["/var/run/furaia-staff-keys"]
USER 1000:1000
EXPOSE 8080
ENTRYPOINT ["/bin/bash", "/var/www/html/infrastructure/container/entrypoint.sh"]
CMD ["api"]
