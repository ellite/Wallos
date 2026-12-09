#!/bin/sh

set -euo pipefail

echo "Startup script is running..." > /var/log/startup.log

# Default the PUID and PGID environment variables to 82, otherwise
# set to the user defined ones.
PUID=${PUID:-82}
PGID=${PGID:-82}

# Change the www-data user id and group id to be the user-specified ones
groupmod -o -g "$PGID" www-data
usermod -o -u "$PUID" www-data
chown -R www-data:www-data /var/www/html
chown -R www-data:www-data /tmp
chmod -R 770 /tmp

# nginx is configured dual-stack ([::]:80 ipv6only=off). If the kernel has IPv6
# disabled, that socket cannot be created and nginx exits, so listen on IPv4 only.
if [ ! -e /proc/net/if_inet6 ]; then
  echo "IPv6 not available, configuring nginx to listen on IPv4 only"
  sed -i 's/listen\( *\)\[::\]:80 ipv6only=off;/listen\180;/' /etc/nginx/nginx.conf /etc/nginx/http.d/default.conf
fi

# PIDs we’ll track
PHP_FPM_PID=
NGINX_PID=
CROND_PID=
shutdown_in_progress=0

shutdown_once() {
  exit_signal=$?
  kill_signal=$(kill -l "$exit_signal" 2>/dev/null || echo "$exit_signal")

  [ "$shutdown_in_progress" -eq 1 ] && return 0
  shutdown_in_progress=1

  echo "Got signal: $kill_signal - Shutting down gracefully... "
  # nginx wants QUIT for graceful
  nginx -s quit || true
  # php-fpm graceful quit as well
  [ -n "${PHP_FPM_PID}" ] && kill -QUIT "${PHP_FPM_PID}" 2>/dev/null || true
  # cron can just get TERM
  [ -n "${CROND_PID}" ] && kill -TERM "${CROND_PID}" 2>/dev/null || true
  echo "Graceful shutdown complete."
}

# Handle all common stop signals
trap 'shutdown_once' SIGTERM SIGINT SIGQUIT

# Create / migrate the database BEFORE nginx accepts traffic and before
# scheduled jobs start. Otherwise a concurrent request can open SQLite with
# default flags and create an empty wallos.db, so createdatabase.php skips the
# full schema and migrations fail (e.g. "no such table: user").
mkdir -p /var/www/html/db /var/www/html/images/uploads/logos/avatars
chmod -R 755 /var/www/html/db/ /var/www/html/images/uploads/logos
chown -R www-data:www-data /var/www/html/db/ /var/www/html/images/uploads/logos

echo "Initializing database..."
# Don't let a failure here abort startup (set -e): keep the web UI reachable.
/usr/local/bin/php /var/www/html/endpoints/cronjobs/createdatabase.php || echo "WARNING: createdatabase.php failed"
/usr/local/bin/php /var/www/html/endpoints/db/migrate.php || echo "WARNING: migrate.php failed"

chmod -R 755 /var/www/html/db/ /var/www/html/images/uploads/logos
chown -R www-data:www-data /var/www/html/db/ /var/www/html/images/uploads/logos

# Install the scheduled jobs on every start, including existing containers.
# Removing this crontab disables renewal/cancellation reminders and email queues.
# It must stay the only copy crond reads.
crontab /etc/wallos/cronjobs

# Start both PHP-FPM and Nginx
echo "Launching php-fpm"
php-fpm -F &
PHP_FPM_PID=$!

echo "Launching crond"
crond -f &
CROND_PID=$!

echo "Launching nginx"
nginx -g 'daemon off;' &
NGINX_PID=$!

touch ~/startup.txt

# Run updatenextpayment.php and wait for it to finish
timeout 300 /usr/local/bin/php /var/www/html/endpoints/cronjobs/updatenextpayment.php || echo "Warning: updatenextpayment exited with status $?" >&2

# Run updateexchange.php
timeout 300 /usr/local/bin/php /var/www/html/endpoints/cronjobs/updateexchange.php || echo "Warning: updateexchange exited with status $?" >&2

# Run checkforupdates.php
timeout 300 /usr/local/bin/php /var/www/html/endpoints/cronjobs/checkforupdates.php || echo "Warning: checkforupdates exited with status $?" >&2

# Essentially wait until all child processes exit
wait
