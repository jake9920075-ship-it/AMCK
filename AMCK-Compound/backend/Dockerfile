FROM php:8.2-apache

RUN docker-php-ext-install pdo pdo_mysql \
    && a2enmod rewrite headers

# Configure PHP sessions
RUN mkdir -p /var/lib/php/sessions \
    && chown -R www-data:www-data /var/lib/php/sessions \
    && chmod 700 /var/lib/php/sessions \
    && echo "session.save_path=/var/lib/php/sessions" > /usr/local/etc/php/conf.d/sessions.ini \
    && echo "session.gc_maxlifetime=2592000" >> /usr/local/etc/php/conf.d/sessions.ini \
    && echo "session.cookie_lifetime=2592000" >> /usr/local/etc/php/conf.d/sessions.ini

WORKDIR /var/www/html

COPY . /var/www/html/

RUN chown -R www-data:www-data /var/www/html

EXPOSE 80

CMD ["apache2-foreground"]
