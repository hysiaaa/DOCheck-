#!/bin/sh
set -e
DATA="${DOCK_DATA_DIR:-/var/data}"
mkdir -p "$DATA"
chown -R www-data:www-data "$DATA"   # Render mounts persistent disks as root
chmod 770 "$DATA"

if [ -z "$SECRET_KEY" ] || [ -z "$DATA_KEY" ]; then
  echo "WARNING: SECRET_KEY and DATA_KEY are not set. Keys will be generated into $DATA, so data is unreadable if that folder is lost." >&2
fi

# Create/upgrade the database and the first administrator before serving traffic.
su -s /bin/sh www-data -c "php /var/www/app/private/setup.php" || echo "setup.php reported a problem (see messages above)" >&2

exec apache2-foreground
