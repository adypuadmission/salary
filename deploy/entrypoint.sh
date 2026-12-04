#!/bin/sh
# Start-up: listen on $PORT, set the public URL, create the demo data once, then run Apache.
set -e
APP=/var/www/html/administrator/payroll
PORT="${PORT:-10000}"
sed -i "s/^Listen .*/Listen ${PORT}/" /etc/apache2/ports.conf
sed -i "s/<VirtualHost \*:[0-9]*>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-enabled/000-default.conf
if [ -n "$RENDER_EXTERNAL_URL" ] && [ -z "$PAYROLL_PUBLIC_URL" ]; then
  export PAYROLL_PUBLIC_URL="$RENDER_EXTERNAL_URL/administrator/payroll"
fi
if [ "${PAYROLL_SEED_DEMO:-0}" = "1" ] && [ ! -f "$APP/data/payroll.sqlite" ]; then
  if [ -z "$PAYROLL_DEMO_PASSWORD" ]; then
    echo "Refusing to create demo logins: set PAYROLL_DEMO_PASSWORD (a long random value)." >&2; exit 1
  fi
  (cd "$APP" && php tools/seed_demo.php)
  rm -rf "$APP/sample_data"
  chown -R www-data:www-data "$APP/data"
fi
exec apache2-foreground
