# Foliore Web on the official PHP image with Apache.
#
#   docker compose up -d            # then open http://localhost:8080
#
# Build it from the unzipped foliore-web-docker ZIP of a release, which
# includes Foliore's Google sign-in. Built from a clone of the repository, Google Drive needs your own
# Google client in config.php (see the README).
#
# The code stays read-only in /var/www/html. config.php and the library live
# in the /var/lib/foliore volume, so a new image keeps them.
FROM php:8.3-apache

# pdo_sqlite, sodium, curl, openssl, mbstring, dom and fileinfo come with the
# image. Add zip (EPUB files), gd (cover thumbnails) and intl, keeping only the
# libraries they need at run time.
RUN set -eux; \
    savedAptMark="$(apt-mark showmanual)"; \
    apt-get update; \
    apt-get install -y --no-install-recommends libicu-dev libjpeg62-turbo-dev libpng-dev libwebp-dev libzip-dev; \
    docker-php-ext-configure gd --with-jpeg --with-webp; \
    docker-php-ext-install -j"$(nproc)" gd intl zip; \
    apt-mark auto '.*' > /dev/null; \
    apt-mark manual $savedAptMark; \
    extDir="$(php -r 'echo ini_get("extension_dir");')"; \
    ldd "$extDir"/*.so \
        | awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) { next }; gsub("^/(usr/)?", "", so); printf "*%s\n", so }' \
        | sort -u | xargs -r dpkg-query --search | cut -d: -f1 | sort -u | xargs -r apt-mark manual; \
    apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false; \
    rm -rf /var/lib/apt/lists/*; \
    for extension in gd intl zip pdo_sqlite sodium curl; do php -m | grep -qx "$extension"; done

RUN set -eux; \
    a2enmod headers remoteip; \
    mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php.ini $PHP_INI_DIR/conf.d/foliore.ini
COPY docker/apache.conf /etc/apache2/conf-enabled/foliore.conf
COPY docker/entrypoint.sh /usr/local/bin/foliore-entrypoint

COPY . /var/www/html/
RUN set -eux; \
    cd /var/www/html; \
    rm -rf docker Dockerfile compose.yaml .dockerignore; \
    chown -R root:root .; \
    chmod -R a+rX,go-w .; \
    mkdir -p /var/lib/foliore; \
    chown www-data:www-data /var/lib/foliore

ENV FOLIORE_CONFIG_DIR=/var/lib/foliore
VOLUME /var/lib/foliore
EXPOSE 80
HEALTHCHECK --interval=1m --timeout=5s --start-period=10s CMD curl -fsS -o /dev/null http://127.0.0.1/ || exit 1
ENTRYPOINT ["foliore-entrypoint"]
CMD ["apache2-foreground"]
