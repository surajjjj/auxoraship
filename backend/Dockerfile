# One image for the API, the queue workers and the scheduler.
ARG BASE=ubuntu:26.04
FROM ${BASE}
ENV DEBIAN_FRONTEND=noninteractive COMPOSER_ALLOW_SUPERUSER=1
RUN apt-get update && apt-get install -y --no-install-recommends ca-certificates tini php-cli php-fpm php-pgsql php-redis php-intl php-gd php-zip php-bcmath php-mbstring php-xml php-curl composer unzip \
 && rm -rf /var/lib/apt/lists/* \
 && V=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;') \
 && ln -s /usr/sbin/php-fpm$V /usr/local/bin/php-fpm && ln -s /etc/php/$V /etc/php/now
COPY docker/php.ini /tmp/php.ini
RUN cp /tmp/php.ini /etc/php/now/cli/conf.d/99-auxoraship.ini && cp /tmp/php.ini /etc/php/now/fpm/conf.d/99-auxoraship.ini
COPY docker/fpm.conf /etc/php/now/fpm/auxoraship.conf
WORKDIR /srv
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction
COPY . .
RUN composer dump-autoload --no-dev --optimize && php artisan package:discover --ansi \
 && mkdir -p storage/app/private storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs && chown -R www-data:www-data storage bootstrap/cache
USER www-data
EXPOSE 9000
ENTRYPOINT ["tini", "--", "docker/start.sh"]
CMD ["php-fpm", "-F", "-y", "/etc/php/now/fpm/auxoraship.conf"]
