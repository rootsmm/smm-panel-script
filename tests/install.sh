#!/bin/bash
# The server commands of https://rootsmm.com/guides/how-to-make-smm-panel-free, one by one, on an Ubuntu 24.04 with nothing on it. Then a look from outside.
set -euo pipefail
export DEBIAN_FRONTEND=noninteractive
sudo apt update -qq && sudo apt install -y -qq git caddy php-fpm php-curl php-sqlite3 >/dev/null
cd /srv && sudo git clone -q -b "${BRANCH:-main}" "https://github.com/${REPO:-rootsmm/smm-panel-script}" smm-panel-script
cd smm-panel-script && sudo cp config.sample.php config.php
sudo mkdir data && sudo chown www-data data
printf ':80 {\n    root * /srv/smm-panel-script/public\n    php_fastcgi unix//run/php/php-fpm.sock\n    file_server\n}\n' | sudo tee /etc/caddy/Caddyfile >/dev/null
sudo systemctl restart caddy
sudo -u www-data php /srv/smm-panel-script/cron.php

bad=0
check() { # path, wanted status
  local got; got=$(curl -s -o /tmp/page --path-as-is -w '%{http_code}' "http://localhost$1")
  if [ "$got" != "$2" ] || grep -qE 'admin_password|CREATE TABLE|SQLite format' /tmp/page; then echo "WRONG $1: $got"; bad=1; else echo "ok $1 $got"; fi
}
for p in / /register /login /style.css /app.js; do check "$p" 200; done
for p in /config.php /schema.sql /data/panel.sqlite /.git/config; do check "$p" 404; done
for p in /../config.php /../data/panel.sqlite /%2e%2e/config.php; do got=$(curl -s --path-as-is "http://localhost$p" | grep -cE 'admin_password|SQLite format' || true); [ "$got" = 0 ] && echo "closed $p" || { echo "OPEN $p"; bad=1; }; done
curl -s http://localhost/ | grep -o 'Test followers' || bad=1
exit $bad
