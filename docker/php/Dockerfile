# Toolbox for Composer, WP-CLI and the tests. The site itself runs in the official WordPress image.
ARG PHP_VERSION=8.3
FROM php:${PHP_VERSION}-cli

RUN apt-get update \
	&& apt-get install -y --no-install-recommends git libzip-dev unzip zip \
	&& rm -rf /var/lib/apt/lists/* \
	&& docker-php-ext-install -j"$(nproc)" mysqli zip

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

RUN curl -fsSL -o /usr/local/bin/wp https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar \
	&& chmod +x /usr/local/bin/wp \
	&& echo 'memory_limit=1G' > /usr/local/etc/php/conf.d/awardflow.ini

ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_CACHE_DIR=/cache/composer

WORKDIR /app
