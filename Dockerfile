FROM php:8.4-cli-alpine

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

ENV COMPOSER_ALLOW_SUPERUSER=1

COPY composer.json composer.lock ./

RUN composer install \
    --no-dev \
    --no-interaction \
    --prefer-dist \
    --no-autoloader

COPY src/ ./src/
COPY bin/ ./bin/

RUN composer dump-autoload --no-dev --optimize

RUN php -r 'foreach (["pdo_sqlite", "simplexml"] as $ext) { if (!extension_loaded($ext)) exit(1); }'

USER 1000:1000

EXPOSE 8000

CMD ["php", "-d", "memory_limit=192M", "/app/bin/server.php"]
