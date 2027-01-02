#!/bin/sh

set -eu

function set_cfg() {
    if [ -L "/var/www/inc/$1" ]; then
        echo "INFO: Resetting $1"
        rm "/var/www/inc/$1"
        cp "/code/inc/$1" "/var/www/inc/$1"
        chown www-data "/var/www/inc/$1"
        chgrp www-data "/var/www/inc/$1"
        chmod 600 "/var/www/inc/$1"
    else
        echo "INFO: Using existing $1"
    fi
}

if ! mountpoint -q /var/www; then
    echo "WARNING: '/var/www' is not a mountpoint. All the data will remain inside the container!"
fi

if [ ! -w /var/www ] ; then
    echo "ERROR: '/var/www' is not writable. Closing."
    exit 1
fi

if [ -z  "${XDEBUG_OUT_DIR:-''}" ] ; then
    echo "INFO: Initializing xdebug out directory at $XDEBUG_OUT_DIR"
    mkdir -p "$XDEBUG_OUT_DIR"
    chown www-data "$XDEBUG_OUT_DIR"
    chgrp www-data "$XDEBUG_OUT_DIR"
    chmod 755 "$XDEBUG_OUT_DIR"
fi

# Drop links whose file no longer exists in the image (left behind by earlier versions).
find /var/www -maxdepth 1 -type l ! -exec test -e {} \; -delete

# Link the entrypoints from the exposed directory.
ln -nfs \
    /code/tools/ \
    /code/*.php \
    /code/404.html \
    /code/LICENSE.* \
    /code/install.sql \
    /var/www/
# Static files accessible from the webserver must be copied.
cp -ur /code/static /var/www/
cp -ur /code/stylesheets /var/www/
# cp never deletes: remove what earlier versions copied. A server's checkout may still hold these files.
while read -r file; do
    [ -z "$file" ] || rm -f "/var/www/$file"
done < /code/docker/php/removed-files.txt
for dir in stylesheets/solunar static/froot static/america; do
    rmdir "/var/www/$dir" 2>/dev/null || true
done

# Ensure correct permissions are set, since this might be bind mount.
chown www-data /var/www
chgrp www-data /var/www

# Install the default robots.txt if there is none, or only an empty one.
[ -s /var/www/robots.txt ] || cp /code/docker/php/robots.txt /var/www/robots.txt

# Link the cache and tmp files directory.
ln -nfs /var/tmp/vichan /var/www/tmp

# Link the javascript directory.
ln -nfs /code/js /var/www/

# Link the html templates directory and it's cache.
ln -nfs /code/templates /var/www/
ln -nfs -T /var/cache/template-cache /var/www/templates/cache
chown -h www-data /var/www/templates/cache
chgrp -h www-data /var/www/templates/cache

# Link the generic cache.
ln -nfs -T /var/cache/gen-cache /var/www/tmp/cache
chown -h www-data /var/www/tmp/cache
chgrp -h www-data /var/www/tmp/cache

# Create the included files directory and link them
install -d -m 700 -o www-data -g www-data /var/www/inc
for file in /code/inc/*; do
    file="${file##*/}"
    if [ ! -e /var/www/inc/$file ]; then
        ln -s /code/inc/$file /var/www/inc/
    fi
done

# instance-config.php is fully environment-driven (DB creds, keys and feature
# flags all come from getenv), so it holds no per-instance secrets. Always
# refresh it from the image so code changes take effect on every redeploy —
# set_cfg would keep the stale first-boot copy because it only updates a symlink.
rm -f /var/www/inc/instance-config.php
cp /code/inc/instance-config.php /var/www/inc/instance-config.php
chown www-data /var/www/inc/instance-config.php
chgrp www-data /var/www/inc/instance-config.php
chmod 600 /var/www/inc/instance-config.php

# secrets.php stays per-instance (seeded once if it was missing).
set_cfg 'secrets.php'

# Link the composer dependencies.
ln -nfs /code/vendor /var/www/

# Start the php-fpm server.
exec php-fpm
