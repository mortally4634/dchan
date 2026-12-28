# Based on https://github.com/dead-guru/devichan/blob/master/php-fpm/Dockerfile

FROM composer:2 AS composer
FROM php:8.6.1-fpm-alpine

RUN apk add --no-cache \
    zlib \
    zlib-dev \
    libpng \
    libpng-dev \
    libjpeg-turbo \
    libjpeg-turbo-dev \
    libwebp \
    libwebp-dev \
    libcurl \
    curl-dev \
    imagemagick \
    graphicsmagick \
    gifsicle \
    ffmpeg \
    exiftool \
    bind-tools \
    gettext \
    gettext-dev \
    icu-dev \
    oniguruma \
    oniguruma-dev \
    libmcrypt \
    libmcrypt-dev \
    lz4-libs \
    lz4-dev \
    imagemagick-dev \
    pcre-dev \
    libzip \
    libzip-dev \
    gmp \
    gmp-dev \
    $PHPIZE_DEPS \
    && docker-php-ext-configure gd \
        --with-webp=/usr/include/webp \
        --with-jpeg=/usr/include \
    && docker-php-ext-install -j$(nproc) \
        gd \
        curl \
        bcmath \
        gmp \
        pdo_mysql \
        gettext \
        intl \
        mbstring \
        zip \
    # opcache is now compiled statically into php:8.6.x, so it is no longer an installable ext.
    # php:8.4+ images ship no PEAR/pecl, and the current *stable* igbinary/redis/imagick releases
    # do not compile against the PHP 8.6 internal API, so build them from upstream source. Pinned
    # to specific commits for reproducible builds, taken from each project's default branch as of
    # 2026-12-27 (igbinary master, phpredis develop, imagick master). Bump these to a tagged
    # release once upstream ships 8.6-compatible stable releases. codeload serves a bare commit
    # SHA at /tar.gz/<sha> just like a branch ref.
    && for spec in \
         igbinary/igbinary@37e35736ac9deb303142b8eda957911a9336769a \
         phpredis/phpredis@9fd83f750096163326df5babc58ab5e331a4660f \
         Imagick/imagick@6e058f221ce6e51173608b99da6e47e45b621934 ; do \
         repo="${spec%@*}"; ref="${spec#*@}"; name="${repo##*/}" \
         && echo "=== building $name ($ref) ===" \
         && curl -fsSL "https://codeload.github.com/$repo/tar.gz/$ref" -o "/tmp/$name.tgz" \
         && mkdir -p "/tmp/src-$name" \
         && tar -xf "/tmp/$name.tgz" -C "/tmp/src-$name" --strip-components=1 \
         && ( cd "/tmp/src-$name" && phpize && ./configure && make -j"$(nproc)" && make install ) \
         || exit 1; \
       done \
    && docker-php-ext-enable \
        igbinary \
        redis \
        imagick \
    && apk del \
        zlib-dev \
        libpng-dev \
        libjpeg-turbo-dev \
        libwebp-dev \
        curl-dev \
        gettext-dev \
        oniguruma-dev \
        libmcrypt-dev \
        lz4-dev \
        imagemagick-dev \
        pcre-dev \
        libzip-dev \
        gmp-dev \
        $PHPIZE_DEPS \
    && rm -rf /var/cache/* \
    && rm -rf /tmp/pear
RUN rmdir /var/www/html \
    && install -d -m 744 -o www-data -g www-data /var/www \
    && install -d -m 700 -o www-data -g www-data /var/tmp/vichan \
    && install -d -m 700 -o www-data -g www-data /var/cache/gen-cache \
    && install -d -m 700 -o www-data -g www-data /var/cache/template-cache

# Copy the bootstrap script. Normalize line endings and ensure it is
# executable, so a CRLF checkout on Windows can't break the shebang.
COPY ./docker/php/bootstrap.sh /usr/local/bin/bootstrap.sh
RUN sed -i 's/\r$//' /usr/local/bin/bootstrap.sh && chmod +x /usr/local/bin/bootstrap.sh

COPY --from=composer /usr/bin/composer /usr/local/bin/composer

# Dependencies come from the manifests first, so this slow layer is only rebuilt when
# composer.json / composer.lock change.
COPY composer.json composer.lock /code/
RUN cd /code && composer install --no-scripts --no-autoloader --no-interaction

# Copy the project (see .dockerignore), then build the autoloader with the source present.
COPY . /code
RUN cd /code && composer dump-autoload -o --no-interaction

WORKDIR "/var/www"
CMD [ "bootstrap.sh" ]
EXPOSE 9000
