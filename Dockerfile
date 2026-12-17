FROM php:8.3-cli
RUN apt-get update && apt-get install -y unzip git libzip-dev && docker-php-ext-install zip pcntl && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html
COPY . .
# Dev dependencies included on purpose: evaluators run the tests in this image.
RUN cp .env.example .env && composer install --no-interaction && php artisan key:generate
