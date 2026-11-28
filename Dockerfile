# Stage 1: Build Vite frontend bundle
FROM node:22-alpine AS frontend-builder

WORKDIR /app
COPY package*.json vite.config.js ./
COPY resources/ ./resources/
RUN npm ci --no-audit --no-fund && npm run build

# Stage 2: PHP 8.2 + Apache runtime for SoilSense Laravel 12
FROM php:8.2-apache

WORKDIR /var/www/html

RUN apt-get update && apt-get install -y --no-install-recommends \
        curl \
        libfreetype6-dev \
        libjpeg62-turbo-dev \
        libpng-dev \
        libsqlite3-dev \
        libwebp-dev \
        libzip-dev \
        unzip \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" gd opcache pcntl pdo_mysql pdo_sqlite zip \
    && rm -rf /var/lib/apt/lists/*

# Configure Apache on unprivileged port 8000 serving /var/www/html/public
RUN a2enmod rewrite headers \
    && sed -ri 's/Listen 80/Listen 8000/' /etc/apache2/ports.conf \
    && sed -ri 's!:80>!:8000>!' /etc/apache2/sites-available/000-default.conf \
    && sed -ri 's!/var/www/html!/var/www/html/public!g' /etc/apache2/sites-available/000-default.conf \
    && printf '<Directory /var/www/html/public>\n    AllowOverride All\n    Require all granted\n</Directory>\nServerTokens Prod\nServerSignature Off\n' > /etc/apache2/conf-available/soilsense.conf \
    && a2enconf soilsense

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts

COPY artisan ./
COPY app/ ./app/
COPY bootstrap/ ./bootstrap/
COPY config/ ./config/
COPY database/ ./database/
COPY public/ ./public/
COPY resources/ ./resources/
COPY routes/ ./routes/
COPY storage/ ./storage/
COPY --from=frontend-builder /app/public/build ./public/build

RUN composer dump-autoload --optimize --no-dev \
    && mkdir -p storage/app/public/avatars storage/database storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && php artisan storage:link || true \
    && chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache /var/www/html/public

USER www-data

EXPOSE 8000

HEALTHCHECK --interval=30s --timeout=5s --start-period=15s --retries=3 \
    CMD curl -fsS http://127.0.0.1:8000/up || exit 1

CMD ["sh", "-c", "if [ \"${DB_CONNECTION:-sqlite}\" = \"sqlite\" ] && [ -n \"${DB_DATABASE:-}\" ] && [ \"${DB_DATABASE}\" != \":memory:\" ]; then mkdir -p \"$(dirname \"$DB_DATABASE\")\" && touch \"$DB_DATABASE\"; fi && php artisan migrate --force --no-interaction && apache2-foreground"]
