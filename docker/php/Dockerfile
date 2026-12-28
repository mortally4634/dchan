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
    # do not compile against the PHP 8.6 internal API. Until tagged releases add 8.6 support we
    # build these three from their upstream default branches (igbinary=master, phpredis=develop,
    # imagick=master). NOTE: tracking moving branches means builds are not fully reproducible;
    # pin to a commit/tag once upstream ships 8.6-compatible releases.
    && for spec in igbinary/igbinary@master phpredis/phpredis@develop Imagick/imagick@master; do \
         repo="${spec%@*}"; branch="${spec#*@}"; name="${repo##*/}" \
         && echo "=== building $name ($branch) ===" \
         && curl -fsSL "https://codeload.github.com/$repo/tar.gz/refs/heads/$branch" -o "/tmp/$name.tgz" \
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
