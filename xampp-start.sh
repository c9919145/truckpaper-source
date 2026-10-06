#!/bin/bash
# Start the XAMPP Apache + MariaDB stack for the TruckPaper replica.
# Runs unprivileged as the current user (no sudo). Site: http://localhost/
# Admin:  http://localhost/admin/
#
# Apache uses XAMPP's httpd + mod_php with .xampp-data/httpd.conf.
# MariaDB uses a project-local datadir (see /Users/macbook/.trucking-db).
set -u
cd "$(dirname "$0")"

PROJ="/Users/macbook/Downloads/trucking 2"
XAMPP="/Applications/XAMPP/xamppfiles"
PID_APACHE="$PROJ/.xampp-data/apache.pid"
SOCK="/Users/macbook/.trucking-db/mysql.sock"

start_mysql() {
  if [ -S "$SOCK" ] && "$XAMPP/bin/mysqladmin" --no-defaults --socket="$SOCK" -u root ping >/dev/null 2>&1; then
    echo "MariaDB already running."
    return 0
  fi
  echo "Starting MariaDB (port 3307, datadir ~/.trucking-db)…"
  ( "$XAMPP/sbin/mysqld" --no-defaults --basedir="$XAMPP" \
      --datadir=/Users/macbook/.trucking-db \
      --socket="$SOCK" --port=3307 --bind-address=127.0.0.1 \
      --pid-file=/Users/macbook/.trucking-db/mysql.pid \
      --log-error="$PROJ/.xampp-data/mariadb-error.log" \
      --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci
  ) >/dev/null 2>&1 &
  for i in $(seq 1 15); do
    [ -S "$SOCK" ] && "$XAMPP/bin/mysqladmin" --no-defaults --socket="$SOCK" -u root ping >/dev/null 2>&1 && break
    sleep 1
  done
  "$XAMPP/bin/mysqladmin" --no-defaults --socket="$SOCK" -u root ping >/dev/null 2>&1 && echo "MariaDB up." || echo "MariaDB failed — see .xampp-data/mariadb-error.log"
}

start_apache() {
  if [ -f "$PID_APACHE" ] && kill -0 "$(cat "$PID_APACHE")" 2>/dev/null; then
    echo "Apache already running (pid $(cat "$PID_APACHE"))."
    return 0
  fi
  echo "Starting Apache (http://localhost/)…"
  ( "$XAMPP/bin/httpd" -f "$PROJ/.xampp-data/httpd.conf" ) >/dev/null 2>&1 &
  sleep 2
  if curl -s -o /dev/null http://localhost/ ; then
    echo "Apache up — http://localhost/  admin at http://localhost/admin/"
  else
    echo "Apache failed — see .xampp-data/apache-error.log"
  fi
}

case "${1:-all}" in
  mysql)  start_mysql ;;
  apache) start_apache ;;
  all)    start_mysql; start_apache ;;
  *) echo "usage: $0 [all|mysql|apache]"; exit 2 ;;
esac