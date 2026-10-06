# TruckPaper — production web image.
#
# Apache + mod_php serving the static SPA shell, with PHP available for
# /api/auth/* and /admin/*. The application is deliberately buildless: there
# is no package.json and no bundler, so there is no build step to run.
FROM php:8.3-apache

# mod_rewrite drives the SPA fallback and the HTTPS redirect.
RUN a2enmod rewrite headers deflate expires

# Keep Apache's stock config but enable the AllowOverride our .htaccess needs.
RUN sed -ri 's/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf \
 && sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
 && sed -ri 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf \
 && printf 'ServerName localhost\n' > /etc/apache2/conf-available/servername.conf \
 && a2enconf servername

# pdo_mysql is required by admin/inc/bootstrap.php; opcache keeps PHP fast.
RUN docker-php-ext-install pdo_mysql \
 && docker-php-ext-enable opcache

COPY docker/php-production.ini /usr/local/etc/php/conf.d/tp-production.ini

WORKDIR /var/www/html

# Application code. .dockerignore keeps .xampp-data (which contains the local
# database password) and the dev-only scripts/ out of the image.
COPY . /var/www/html/

# Generate js/config.js from the environment. This is how listing photos move to
# object storage: the database stores site-relative paths, so the site only
# needs the origin that serves them. No-op when TP_IMAGE_BASE is unset.
RUN chmod +x docker/render-config.sh \
  && docker/render-config.sh /var/www/html/js/config.js

# The stock image ships a placeholder index; remove it so our SPA shell wins.
RUN rm -f /var/www/html/index.html.orig

RUN chown -R www-data:www-data /var/www/html \
 && mkdir -p /var/lock/apache2 \
 && chmod -R u+rwX,go+rX /var/www/html

EXPOSE 80

# Render (and most Docker hosts) route to $PORT, which defaults to 10000, while
# the stock php:apache image listens on 80. Without this the service deploys
# and then fails every request with a 502 that looks nothing like a port bug.
# The entrypoint repoints Apache at $PORT before starting it.
ENV PORT=80
ENTRYPOINT ["/var/www/html/docker/entrypoint.sh"]

HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
  CMD php -r 'exit(@file_get_contents("http://127.0.0.1:" . (getenv("PORT") ?: 80) . "/") ? 0 : 1);'

CMD ["apache2-foreground"]