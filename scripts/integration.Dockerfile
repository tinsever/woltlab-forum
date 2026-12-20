FROM php:8.4-cli
RUN apt-get update \
 && apt-get install -y --no-install-recommends python3 libfreetype6-dev libjpeg62-turbo-dev \
        libpng-dev libwebp-dev libavif-dev libzip-dev libicu-dev \
 && rm -rf /var/lib/apt/lists/* \
 && docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype --with-avif \
 && docker-php-ext-install -j4 gd zip intl pdo_mysql exif bcmath \
 && printf '%s\n' 'memory_limit=512M' 'max_execution_time=0' 'upload_max_filesize=64M' \
        'post_max_size=80M' 'date.timezone=Europe/Berlin' > /usr/local/etc/php/conf.d/plenum.ini
WORKDIR /app
CMD ["php", "-S", "127.0.0.1:80", "-t", "dev/www", "/app/scripts/dev-router.php"]
