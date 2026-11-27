FROM php:8.2-apache
RUN docker-php-ext-install pdo_mysql \
 && pecl install redis \
 && docker-php-ext-enable redis
RUN a2enmod rewrite
WORKDIR /var/www/html
COPY . /var/www/html
RUN mkdir -p /var/www/html/storage/books /var/www/html/assets/uploads/covers \
 && chown -R www-data:www-data /var/www/html/storage /var/www/html/assets/uploads
RUN printf "upload_max_filesize=25M\npost_max_size=27M\n" > /usr/local/etc/php/conf.d/uploads.ini