# PHP 8.4.28 (CVE-2026-115560, CVE-2026-126714, CVE-2026-129289, CVE-2026-129481 e CVE-2026-129496 no 8.4.27).
# A linha v4 parou na v4.5.3 com o PHP 8.4.27; a correção só existe na v5, no mesmo Debian 13 (Trixie).
FROM docker.io/serversideup/php:8.4.28-fpm-nginx-v5.2.2

ENV PHP_OPCACHE_ENABLE=1

# CVE-2026-111497: a v4.5.3 da imagem base trazia o libbrotli1 1.1.0-2+b7; a correção (1.1.0-2+deb13u1) vem do apt.
# Mantido na v5 por segurança (sem efeito se o pacote já vier corrigido); pode sair quando o scan confirmar.
# CVE-2026-133557 e CVE-2026-133569: o libunbound8 1.26.2-0+deb13u1 da imagem base; a correção (1.26.3-0+deb13u1) vem do apt.
USER root
RUN apt-get update \
    && apt-get install -y --no-install-recommends --only-upgrade libbrotli1 libunbound8 \
    && rm -rf /var/lib/apt/lists/*
USER www-data

COPY --chown=www-data:www-data composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-progress --no-scripts --no-autoloader

COPY --chown=www-data:www-data . .
RUN composer dump-autoload --no-dev --optimize
