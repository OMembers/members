#!/bin/sh
set -eu

logs_dir=/var/www/html/members/www/logs
mkdir -p "${logs_dir}"
chown -R www-data:www-data "${logs_dir}"
chmod -R u+rwX "${logs_dir}"

exec "$@"
