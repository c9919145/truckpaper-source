#!/bin/bash
# Container entrypoint.
#
# Render (and most Docker PaaS providers) inject a PORT variable and route
# traffic to it. The php:apache image hardcodes Apache to port 80, which is
# exactly how a correct-looking image deploys as a permanent 502.
#
# So: read PORT, point Apache at it, then exec normally.
#
# Uses perl -pi rather than `sed -i`. BSD sed (macOS) and GNU sed (Debian) take
# -i differently, which makes sed-in-a-container untestable from a Mac;
# perl -pi behaves identically everywhere, and perl is present in both.
set -euo pipefail

: "${PORT:=80}"
: "${APACHE_DOCUMENT_ROOT:=/var/www/html}"
export APACHE_DOCUMENT_ROOT

# Listen 80 -> Listen $PORT, leaving any other Listen (e.g. 443) alone.
perl -pi -e "s/^Listen 80\$/Listen ${PORT}/" /etc/apache2/ports.conf

# Repoint the plain-HTTP vhost. Glob rather than assume a filename, and never
# reference an unset variable under `set -u`.
for conf in /etc/apache2/sites-available/*.conf; do
  [ -f "$conf" ] || continue
  perl -pi -e "s/<VirtualHost \*:80>/<VirtualHost *:${PORT}>/g" "$conf"
  perl -pi -e "s/<VirtualHost 80>/<VirtualHost ${PORT}>/g" "$conf"
done

# Verify the rewrite actually happened. Without this, a silently-failed
# substitution leaves Apache on port 80 while the platform routes to $PORT:
# every request 502s and nothing in the logs explains why.
if ! grep -q "^Listen ${PORT}\$" /etc/apache2/ports.conf; then
  echo "FATAL: could not move Apache to port ${PORT}." >&2
  echo "--- /etc/apache2/ports.conf ---" >&2
  cat /etc/apache2/ports.conf >&2
  exit 1
fi

if ! grep -rq "VirtualHost \*:${PORT}" /etc/apache2/sites-available/; then
  echo "FATAL: no vhost is listening on port ${PORT}." >&2
  echo "--- /etc/apache2/sites-available ---" >&2
  grep -r "VirtualHost" /etc/apache2/sites-available/ >&2 || true
  exit 1
fi

# Apache needs these to exist and writable at runtime.
mkdir -p /var/run/apache2 /var/lock/apache2

echo "TruckPaper: serving ${APACHE_DOCUMENT_ROOT} on port ${PORT}"

# If an argument was passed, run it instead of starting Apache. This is what
# makes one-shot maintenance work:
#   docker compose run --rm web php admin/inc/seed.php
if [ "$#" -gt 0 ]; then
  exec "$@"
fi

exec apache2-foreground