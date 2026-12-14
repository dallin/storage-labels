FROM php:8.4-apache

# Plain PHP page: curl and json ship with the official image, nothing else to install.
RUN mkdir -p /data && chown www-data:www-data /data

COPY --chown=www-data:www-data index.php qrcode.js sample.json graphic.png favicon.ico /var/www/html/

ENV CACHE_DIR=/data
VOLUME /data
EXPOSE 80

HEALTHCHECK --interval=1m --timeout=5s CMD curl -fsS http://localhost/ -o /dev/null || exit 1
