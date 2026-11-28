FROM php:8.4-apache-bookworm

RUN docker-php-ext-install -j"$(nproc)" pdo_mysql pcntl \
    && a2enmod rewrite \
    && printf 'display_errors=Off\nlog_errors=Off\nexpose_php=Off\npost_max_size=32K\ndate.timezone=UTC\n' \
        > "$PHP_INI_DIR/conf.d/selekt.ini"

WORKDIR /app
COPY docker/site.conf /etc/apache2/sites-available/000-default.conf
COPY public/ public/
COPY src/ src/
COPY bin/ bin/
COPY db/queries/ db/queries/
