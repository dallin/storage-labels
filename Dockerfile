# Small image: Alpine + PHP CLI with only the extensions the page uses,
# served by PHP's built-in web server (plenty for a household tool).
FROM alpine:3.22

RUN apk add --no-cache php84 php84-curl php84-ctype \
 && adduser -D -H -u 33 -s /sbin/nologin app \
 && mkdir -p /data /app && chown app:app /data

COPY --chown=app:app index.php qrcode.js sample.json graphic.png favicon.ico /app/

ENV CACHE_DIR=/data \
    PHP_CLI_SERVER_WORKERS=4
VOLUME /data
USER app
EXPOSE 8080

HEALTHCHECK --interval=1m --timeout=5s CMD wget -q -O /dev/null http://127.0.0.1:8080/ || exit 1

CMD ["php84", "-S", "0.0.0.0:8080", "-t", "/app"]
