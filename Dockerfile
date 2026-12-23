FROM php:8.3-apache

# Расширения: PDO MySQL (база данных) и GD (обработка аватаров)
RUN apt-get update \
    && apt-get install -y --no-install-recommends libjpeg62-turbo-dev libpng-dev libwebp-dev libfreetype6-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype \
    && docker-php-ext-install pdo_mysql gd \
    && rm -rf /var/lib/apt/lists/*

# Корень сайта — каталог public (bootstrap, конфиги и код вне веб-доступа)
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri 's!AllowOverride None!AllowOverride All!g' /etc/apache2/apache2.conf \
    && a2enmod rewrite headers \
    && echo "ServerTokens Prod\nServerSignature Off" >> /etc/apache2/conf-available/security.conf \
    && echo "expose_php = Off\nupload_max_filesize = 4M\npost_max_size = 6M" > /usr/local/etc/php/conf.d/habitflow.ini

WORKDIR /var/www/html
COPY . .
RUN mkdir -p storage/sessions storage/logs public/uploads/avatars \
    && chown -R www-data:www-data storage public/uploads

EXPOSE 80
