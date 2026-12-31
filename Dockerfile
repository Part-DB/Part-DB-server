# syntax=docker/dockerfile:1
ARG BASE_IMAGE=debian:trixie-slim
ARG PHP_VERSION=8.6
ARG NODE_VERSION=22
# Major version of the PostgreSQL client tools (pg_dump, psql) installed from the official PostgreSQL apt repo.
# pg_dump can only dump servers up to its own version, so this should track the latest PostgreSQL release.
ARG POSTGRES_CLIENT_VERSION=18
# Build stage for the composer dependencies, which are used to build the frontend and are copied into the final image.
# Use native platform for the build stages, as their results are platform-independent (emulating other platforms is slow)
FROM --platform=$BUILDPLATFORM node:${NODE_VERSION}-trixie-slim AS vendor-builder
ARG TARGETARCH
WORKDIR /app

# Install composer and minimal PHP for running Symfony commands
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Use BuildKit cache mounts for apt in builder stage
# The PHP version of Debian is too old for Part-DB, so we have to use the sury repository here too
ARG PHP_VERSION
RUN --mount=type=cache,id=apt-cache-node-$TARGETARCH,target=/var/cache/apt \
    --mount=type=cache,id=apt-lists-node-$TARGETARCH,target=/var/lib/apt/lists \
    apt-get update && apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
    && curl -sSLo /usr/share/keyrings/deb.sury.org-php.gpg https://packages.sury.org/php/apt.gpg \
    && . /etc/os-release \
    && echo "deb [signed-by=/usr/share/keyrings/deb.sury.org-php.gpg] https://packages.sury.org/php/ ${VERSION_CODENAME} main" > /etc/apt/sources.list.d/php.list \
    && apt-get update && apt-get install -y --no-install-recommends \
        php${PHP_VERSION}-cli \
        php${PHP_VERSION}-xml \
        php${PHP_VERSION}-mbstring \
        unzip \
        git

# Copy composer files and install dependencies (the PHP extensions are only installed in the final image)
COPY composer.json composer.lock symfony.lock ./

# Use BuildKit cache for Composer downloads
RUN --mount=type=cache,id=composer-cache,target=/root/.cache/composer \
    composer install --no-scripts --no-autoloader --no-dev --prefer-dist --ignore-platform-reqs

# Build stage for the frontend assets, the autoloader and everything else that requires the source code
FROM vendor-builder AS node-builder

# Copy package files and install node dependencies (some of them are located in vendor/).
# This is done before the source code is copied, so that this layer can be reused if only the source code changed
COPY package.json yarn.lock ./
# Use BuildKit cache for yarn/npm
RUN --mount=type=cache,id=yarn-cache,target=/root/.cache/yarn \
    --mount=type=cache,id=npm-cache,target=/root/.npm \
    yarn install --frozen-lockfile --network-timeout 600000

# Copy all application files needed for cache warmup and webpack build
COPY .env* ./
COPY bin ./bin
COPY config ./config
COPY src ./src
COPY translations ./translations
COPY public ./public
COPY assets ./assets
COPY webpack.config.mjs ./

# Generate the optimized autoloader, which is also used in the final image
RUN composer dump-autoload --classmap-authoritative --no-dev

# Create required directories for cache warmup
RUN mkdir -p var/cache var/log uploads public/media

# Dump translations, which we need for cache warmup
RUN php bin/console cache:warmup -n --env=prod 2>&1

# Copy the assets of the bundles to public/bundles
RUN php bin/console assets:install public -n --env=prod

# Build the assets
RUN yarn build

# Base stage for PHP
FROM ${BASE_IMAGE} AS base
ARG PHP_VERSION
ARG POSTGRES_CLIENT_VERSION
ARG TARGETARCH

# Use BuildKit cache mounts for apt in base stage
RUN --mount=type=cache,id=apt-cache-$TARGETARCH,target=/var/cache/apt \
    --mount=type=cache,id=apt-lists-$TARGETARCH,target=/var/lib/apt/lists \
    apt-get update && apt-get -y install \
      apt-transport-https \
      lsb-release \
      ca-certificates \
      curl \
      zip \
      mariadb-client \
    && curl -sSLo /usr/share/keyrings/deb.sury.org-php.gpg https://packages.sury.org/php/apt.gpg  \
    && sh -c 'echo "deb [signed-by=/usr/share/keyrings/deb.sury.org-php.gpg] https://packages.sury.org/php/ $(lsb_release -sc) main" > /etc/apt/sources.list.d/php.list' \
    && curl -sSLo /usr/share/keyrings/postgresql.asc https://www.postgresql.org/media/keys/ACCC4CF8.asc \
    && sh -c 'echo "deb [signed-by=/usr/share/keyrings/postgresql.asc] https://apt.postgresql.org/pub/repos/apt $(lsb_release -sc)-pgdg main" > /etc/apt/sources.list.d/pgdg.list' \
    && apt-get update && apt-get upgrade -y \
    && apt-get install -y \
      apache2 \
      php${PHP_VERSION} \
      php${PHP_VERSION}-fpm \
      php${PHP_VERSION}-curl \
      php${PHP_VERSION}-gd \
      php${PHP_VERSION}-mbstring \
      php${PHP_VERSION}-xml \
      php${PHP_VERSION}-bcmath \
      php${PHP_VERSION}-gmp \
      php${PHP_VERSION}-intl \
      php${PHP_VERSION}-zip \
      php${PHP_VERSION}-xsl \
      php${PHP_VERSION}-sqlite3 \
      php${PHP_VERSION}-mysql \
      php${PHP_VERSION}-pgsql \
      php${PHP_VERSION}-deepclone \
      gpg \
      sudo \
    && if apt-cache show postgresql-client-${POSTGRES_CLIENT_VERSION} > /dev/null 2>&1; then \
         apt-get -y install postgresql-client-${POSTGRES_CLIENT_VERSION}; \
       else \
         echo "postgresql-client-${POSTGRES_CLIENT_VERSION} not available for this architecture, falling back to distro postgresql-client"; \
         apt-get -y install postgresql-client; \
       fi \
    && apt-get -y autoremove \
    && mkdir -p /var/www/html \
    && chown -R www-data:www-data /var/www/html \
    && rm -rvf /var/www/html/*

# Install composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

ENV APACHE_CONFDIR=/etc/apache2
ENV APACHE_ENVVARS=$APACHE_CONFDIR/envvars

# Configure apache 2 (taken from https://github.com/docker-library/php/blob/master/8.2/bullseye/apache/Dockerfile)
# generically convert lines like
#   export APACHE_RUN_USER=www-data
# into
#   : ${APACHE_RUN_USER:=www-data}
#   export APACHE_RUN_USER
# so that they can be overridden at runtime ("-e APACHE_RUN_USER=...")
RUN sed -ri 's/^export ([^=]+)=(.*)$/: ${\1:=\2}\nexport \1/' "$APACHE_ENVVARS" && \
    set -eux; . "$APACHE_ENVVARS" && \
    ln -sfT /dev/stderr "$APACHE_LOG_DIR/error.log" && \
    ln -sfT /dev/stdout "$APACHE_LOG_DIR/access.log" && \
    ln -sfT /dev/stdout "$APACHE_LOG_DIR/other_vhosts_access.log" && \
    chown -R --no-dereference "$APACHE_RUN_USER:$APACHE_RUN_GROUP" "$APACHE_LOG_DIR"

# ---

FROM scratch AS apache-config
ARG PHP_VERSION
# Configure php-fpm to log to stdout of the container (stdout of PID 1)
# We have to use /proc/1/fd/1 because /dev/stdout or /proc/self/fd/1 does not point to the container stdout (because we use apache as entrypoint)
# We also disable the clear_env option to allow the use of environment variables in php-fpm
COPY <<EOF /etc/php/${PHP_VERSION}/fpm/pool.d/zz-docker.conf
[global]
error_log = /proc/1/fd/1
log_limit = 8096

[www]
access.log = /proc/1/fd/1
catch_workers_output = yes
decorate_workers_output = no
clear_env = no
EOF

# PHP files should be handled by PHP, and should be preferred over any other file type
COPY <<EOF /etc/apache2/conf-available/docker-php.conf
<FilesMatch \\.php$>
	SetHandler application/x-httpd-php
</FilesMatch>

DirectoryIndex disabled
DirectoryIndex index.php index.html

<Directory /var/www/>
	Options -Indexes
	AllowOverride All
</Directory>
EOF

# Enable opcache and configure it recommended for symfony (see https://symfony.com/doc/current/performance.html)
COPY <<EOF /etc/php/${PHP_VERSION}/fpm/conf.d/symfony-recommended.ini
opcache.memory_consumption=256
opcache.max_accelerated_files=20000
; Do not disable opcache.validate_timestamps here: PHP-FPM would keep using the old container after "cache:clear" was run
; via the console (e.g. after parameters.yaml was changed), until the docker container is restarted
; Configure Realpath cache for performance
realpath_cache_size=4096K
realpath_cache_ttl=600
EOF

# Increase upload limit and enable preloading (disabled for now, as it does not seem to work properly, and require prod env anyway)
COPY <<EOF /etc/php/${PHP_VERSION}/fpm/conf.d/partdb.ini
upload_max_filesize=256M
post_max_size=300M
max_input_vars=8000
memory_limit=512M
;opcache.preload_user=www-data
;opcache.preload=/var/www/html/config/preload.php
EOF

COPY ./.docker/symfony.conf /etc/apache2/sites-available/symfony.conf
COPY --chmod=755 ./.docker/healthcheck.sh /usr/local/bin/partdb-healthcheck
COPY --chmod=755 ./.docker/partdb-scheduler.sh /usr/local/bin/partdb-scheduler
COPY ./.docker/mariadb-client.cnf /etc/mysql/conf.d/partdb-client.cnf

# ---

FROM base
ARG PHP_VERSION

# Set working dir
WORKDIR /var/www/html
COPY --from=apache-config / /

# Setup apache2
RUN a2dissite 000-default.conf && \
    a2ensite symfony.conf && \
    a2enmod proxy_fcgi setenvif && \
    a2enconf php${PHP_VERSION}-fpm && \
    a2enconf docker-php && \
    a2enmod rewrite headers filter deflate brotli

USER www-data

RUN mkdir -p vendor var/cache var/log uploads public/media

# Copy the composer dependencies before the source code, so that this layer only changes if the dependencies changed
COPY --from=vendor-builder --chown=www-data:www-data /app/vendor ./vendor

COPY --chown=www-data:www-data . .

# Copy everything that was generated from the source code: the autoloader, the assets of the bundles and the frontend.
# No cache is created here, as it must contain the configuration of the user, and is therefore built on the first start
COPY --from=node-builder --chown=www-data:www-data /app/vendor/composer ./vendor/composer
COPY --from=node-builder --chown=www-data:www-data /app/vendor/autoload.php /app/vendor/autoload_runtime.php ./vendor/
COPY --from=node-builder --chown=www-data:www-data /app/public/bundles ./public/bundles
COPY --from=node-builder --chown=www-data:www-data /app/public/build ./public/build

# Use docker env to output logs to stdout
ENV APP_ENV=docker
ENV DATABASE_URL="sqlite:///%kernel.project_dir%/uploads/app.db"

USER root

# Marker file, so that bin/console can detect that it runs inside the Part-DB docker image (e.g. to warn about sudo without -E)
RUN touch /etc/partdb-docker

# Do not reset the environment when using sudo, so that "sudo -u www-data php bin/console" behaves like "sudo -E" and keeps
# the container env vars (APP_ENV, DATABASE_URL, etc.). Only root can use sudo in the container, so this is not a security issue.
RUN echo 'Defaults !env_reset' > /etc/sudoers.d/partdb-keep-env && \
    chmod 0440 /etc/sudoers.d/partdb-keep-env && \
    visudo -cf /etc/sudoers.d/partdb-keep-env

# Replace the php version placeholder in the entry point, with our php version
RUN sed -i "s/PHP_VERSION/${PHP_VERSION}/g" ./.docker/partdb-entrypoint.sh

# Copy entrypoint and apache2-foreground to /usr/local/bin and make it executable
# Convert CRLF -> LF and install entrypoint scripts with executable mode
RUN sed -i 's/\r$//' ./.docker/partdb-entrypoint.sh ./.docker/apache2-foreground && \
    install -m 0755 ./.docker/partdb-entrypoint.sh /usr/local/bin/ && \
    install -m 0755 ./.docker/apache2-foreground /usr/local/bin/
ENTRYPOINT ["partdb-entrypoint.sh"]
CMD ["/usr/local/bin/apache2-foreground"]

# https://httpd.apache.org/docs/2.4/stopping.html#gracefulstop
STOPSIGNAL SIGWINCH

EXPOSE 80

HEALTHCHECK --interval=60s --timeout=15s --start-period=300s CMD partdb-healthcheck

VOLUME ["/var/www/html/uploads", "/var/www/html/public/media"]
