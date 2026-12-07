# Ambiente local, copiado dos estágios base e dev do yuv-be. O Dockerfile da raiz é o do deploy.
FROM php:8.4-fpm-bookworm AS base
COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions gd intl mongodb opentelemetry pdo_mysql protobuf redis sockets zip
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/php-fpm.conf /usr/local/etc/php-fpm.d/www.conf

FROM base AS dev
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/dev/php.ini /usr/local/etc/php/conf.d/zzz-app-dev.ini
COPY docker/dev/php-fpm.conf /usr/local/etc/php-fpm.d/zzz-dev.conf
COPY docker/dev/entrypoint.sh /usr/local/bin/entrypoint
ENV COMPOSER_ALLOW_SUPERUSER=1
WORKDIR /var/www/html
EXPOSE 9000
ENTRYPOINT ["entrypoint"]
CMD ["php-fpm"]
