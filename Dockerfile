FROM php:8.3-alpine

ENV COMPOSER_ALLOW_SUPERUSER=1

RUN apk add --no-cache \
    php-mbstring \
    php-xml \
    php-ctype \
    php-json \
    php-tokenizer \
    php-openssl \
    php-session \
    php-xmlwriter \
    php-xmlreader \
    php-simplexml \
    php-dom \
    php-xml \
    php-curl \
    php-phar \
    php-iconv \
    php-fileinfo \
    php-zip \
    php-gd \
    php-intl

WORKDIR /app

RUN curl -sS https://getcomposer.org/installer | php

# Copy the application before Composer runs Symfony auto-scripts.
COPY . .

# The committed lockfile pins Symfony 7.1, which is blocked by Composer's
# security audit. Resolve the supported Symfony 7.4 line for this image.
RUN rm -f composer.lock && php composer.phar update --no-dev --prefer-dist --no-interaction --no-progress

CMD chmod -R 777 /app/var/cache /app/var/log && /app/bin/console cache:clear

EXPOSE 1010
