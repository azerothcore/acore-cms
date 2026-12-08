FROM wordpress:php8.3-fpm

ARG USER_ID=1000
ARG GROUP_ID=1000

# Update package list and install required packages
RUN apt-get update -y \
  && apt-get install -y \
     libfreetype6-dev \
     libmcrypt-dev \
     git \
     libxml2-dev \
     libpng-dev \
     zlib1g-dev \
     libgd3 \
     libonig-dev \
     libgd-dev \
     libicu-dev \
     libgmp-dev \
     redis-tools \
     procps \
     wget \
     netcat-openbsd \
     sendmail \
     socat \
     acl \
     libfcgi0ldbl \
     && apt-get clean -y

# Install PHP extensions
RUN docker-php-ext-install soap \
    && docker-php-ext-install mbstring \
    && docker-php-ext-install pdo_mysql \
    && docker-php-ext-install opcache \
    && docker-php-ext-install mysqli \
    && docker-php-ext-configure intl \
    && docker-php-ext-install intl \
    && docker-php-ext-configure gd --with-freetype=/usr/include/ --with-jpeg=/usr/include/ \
    && docker-php-ext-install -j$(nproc) gd \
    && docker-php-ext-install gmp

# Install Redis PHP extension
ARG REDIS_PECL_VERSION=6.3.0

RUN curl -fsSL -o /tmp/redis.tgz \
    "https://pecl.php.net/get/redis-${REDIS_PECL_VERSION}.tgz" \
    && pecl install /tmp/redis.tgz \
    && docker-php-ext-enable redis \
    && rm -f /tmp/redis.tgz

# Loads before the mounted upload.ini, which can still override these values
COPY data/docker/php-security.ini /usr/local/etc/php/conf.d/security.ini

# Install Composer
RUN curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer

# WP-CLI 3 no longer forces memory_limit=-1, and loading WooCommerce's REST-based
# CLI commands needs more than the 128M set for PHP-FPM in upload.ini.
RUN wget --no-check-certificate -O /usr/local/bin/wp-cli.phar \
       https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar \
    && printf '#!/bin/sh\nexec php -d memory_limit=-1 /usr/local/bin/wp-cli.phar "$@"\n' > /usr/local/bin/wp \
    && chmod +x /usr/local/bin/wp

# Add init script for runtime configuration
RUN mkdir -p /usr/local/bin/apps/
COPY apps/init /usr/local/bin/apps/init
COPY apps/bash-lib /usr/local/bin/apps/bash-lib
RUN chmod +x /usr/local/bin/apps/init/init.sh
RUN chmod +x /usr/local/bin/apps/init/healthcheck.sh

# Remove and re-add www-data user with specified UID and GID
RUN deluser www-data \
    && addgroup --gid $GROUP_ID www-data \
    && adduser --disabled-password --gecos '' --uid $USER_ID --gid $GROUP_ID www-data \
    && passwd -d www-data

ENTRYPOINT ["bash", "/usr/local/bin/apps/init/init.sh"]