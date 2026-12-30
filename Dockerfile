# BookShelfAware: PHP 8.3 + Apache
FROM php:8.3-apache

# pdo_sqlite, curl and mbstring are already built in; add MySQL support.
RUN docker-php-ext-install pdo_mysql \
 && a2enmod headers rewrite \
 && { echo 'expose_php = Off'; echo 'upload_max_filesize = 10M'; echo 'post_max_size = 24M'; } > /usr/local/etc/php/conf.d/booklib.ini

COPY --chown=www-data:www-data . /var/www/html/
RUN rm -f /var/www/html/config.php /var/www/html/data/*.sqlite

HEALTHCHECK --interval=30s --timeout=5s --start-period=20s \
  CMD php -r 'exit(@file_get_contents("http://127.0.0.1/login.php") === false ? 1 : 0);'
