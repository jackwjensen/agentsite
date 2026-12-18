# A floating tag on purpose: Docker Hub rebuilds it for every PHP 8.5 release,
# so `docker compose build --pull` is all it takes to get a security fix. See
# "Keeping a site patched" in SECURITY.md.
FROM php:8.5-fpm-alpine

RUN apk add --no-cache nginx supervisor

# The image ships WITHOUT a php.ini, which means PHP's compiled-in defaults —
# display_errors = On among them: every warning, with the server's file
# paths, printed into the page a visitor sees. Start from the production
# ini, then state the settings that matter explicitly so a later edit of the
# base file cannot silently undo them. Errors still reach `docker logs`
# (log_errors; the image's FPM pool sends worker errors to stderr).
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
 && printf '%s\n' \
      'expose_php = Off' \
      'display_errors = Off' \
      'display_startup_errors = Off' \
      'log_errors = On' \
      > "$PHP_INI_DIR/conf.d/hardening.ini"

COPY docker/nginx.conf /etc/nginx/nginx.conf
COPY docker/supervisord.conf /etc/supervisord.conf
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

WORKDIR /var/www/html

EXPOSE 80

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["/usr/bin/supervisord", "-c", "/etc/supervisord.conf"]
