FROM roundcube/roundcubemail:1.7.x-apache
COPY imgboard_admin /usr/src/roundcubemail/plugins/imgboard_admin
COPY config.php /var/roundcube/config/imgboard.php
COPY cli.php test.php /opt/imgboard/
COPY apache.conf /etc/apache2/conf-enabled/zz-imgboard.conf
RUN a2enmod headers >/dev/null \
 && echo 'expose_php=Off' > /usr/local/etc/php/conf.d/zz-imgboard.ini \
 && install -d -o www-data -g www-data -m 755 /var/lib/accounts \
 && install -d -o www-data -g www-data -m 750 /var/roundcube/db
