FROM php:8.2-apache

# Extensiones necesarias: SQLite, MySQL, Excel (.xlsx via zip) y UTF-8 (mbstring)
RUN apt-get update && apt-get install -y --no-install-recommends \
        libzip-dev \
        libsqlite3-dev \
        libonig-dev \
        unzip \
    && docker-php-ext-install -j$(nproc) pdo pdo_sqlite pdo_mysql zip mbstring \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

# Permitir .htaccess y ocultar versión del servidor
RUN sed -i 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf \
    && printf "ServerTokens Prod\nServerSignature Off\n" > /etc/apache2/conf-available/security-custom.conf \
    && a2enconf security-custom

# Límites de subida para ficheros Excel/CSV (hasta 12 MB)
RUN printf "upload_max_filesize=12M\npost_max_size=14M\ndate.timezone=Europe/Madrid\n" > /usr/local/etc/php/conf.d/app.ini

WORKDIR /var/www/html
COPY . /var/www/html/

RUN mkdir -p /var/www/html/data \
    && sed -i 's/\r$//' /var/www/html/docker-entrypoint.sh \
    && chown -R www-data:www-data /var/www/html \
    && chmod +x /var/www/html/docker-entrypoint.sh

EXPOSE 10000
ENTRYPOINT ["/var/www/html/docker-entrypoint.sh"]
