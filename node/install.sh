#!/bin/bash
# Install / update the download node on this host (speedtest.mr-joep.nl).
#
#   sudo node/install.sh <main-server-LAN-IP>
#
# Safe to re-run (e.g. after a git pull or when the main server's IP changes):
# secrets are generated once and kept in /root/dlnode-secrets.txt, which also
# holds the values to copy into the MAIN server's config.php.
set -euo pipefail

MAIN_IP=${1:?usage: $0 <main-server-LAN-IP>}
NODE_DIR=$(cd "$(dirname "$0")" && pwd)
SECRETS=/root/dlnode-secrets.txt

# ---- secrets (generated once) ---------------------------------------------------
if [ ! -f "$SECRETS" ]; then
    ( umask 077
      { echo "# Download node secrets. Copy into the MAIN server's config.php."
        echo "node_link_secret=$(openssl rand -hex 32)"
        echo "node_api_secret=$(openssl rand -hex 32)"
        echo "node_callback_key=$(openssl rand -hex 32)"
      } > "$SECRETS" )
    echo "Generated $SECRETS"
fi
# shellcheck disable=SC1090
. "$SECRETS"

# ---- agent config ---------------------------------------------------------------
sed "s|'api_secret' => ''|'api_secret' => '${node_api_secret}'|" \
    "$NODE_DIR/config.example.php" > "$NODE_DIR/config.php"
chown root:www-data "$NODE_DIR/config.php"
chmod 640 "$NODE_DIR/config.php"

install -d -o www-data -g www-data -m 700 /var/tmp/dlnode-upload

# ---- TLS: self-signed stand-in until the Let's Encrypt cert exists ---------------
install -d -m 755 /etc/nginx/ssl
LE=/etc/letsencrypt/live/speedtest.mr-joep.nl
if [ -f "$LE/fullchain.pem" ]; then
    ln -sfn "$LE/fullchain.pem" /etc/nginx/ssl/speedtest.crt
    ln -sfn "$LE/privkey.pem"   /etc/nginx/ssl/speedtest.key
elif [ ! -e /etc/nginx/ssl/speedtest.crt ]; then
    openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj "/CN=speedtest.mr-joep.nl" \
        -keyout /etc/nginx/ssl/speedtest-selfsigned.key -out /etc/nginx/ssl/speedtest-selfsigned.crt 2>/dev/null
    chmod 600 /etc/nginx/ssl/speedtest-selfsigned.key
    ln -sfn /etc/nginx/ssl/speedtest-selfsigned.crt /etc/nginx/ssl/speedtest.crt
    ln -sfn /etc/nginx/ssl/speedtest-selfsigned.key /etc/nginx/ssl/speedtest.key
    echo "Using a temporary self-signed certificate (run certbot, then this script again)."
fi

# ---- PHP-FPM pool + nginx -----------------------------------------------------
sed "s|__NODE_DIR__|$NODE_DIR|g" "$NODE_DIR/php-fpm-dlnode.conf" > /etc/php/8.4/fpm/pool.d/dlnode.conf

( umask 077
  sed -e "s|__LINK_SECRET__|$node_link_secret|g" \
      -e "s|__CALLBACK_KEY__|$node_callback_key|g" \
      -e "s|__MAIN_IP__|$MAIN_IP|g" \
      -e "s|__NODE_DIR__|$NODE_DIR|g" \
      "$NODE_DIR/nginx-speedtest.conf" > /etc/nginx/conf.d/speedtest.conf )

php-fpm8.4 -t
nginx -t
systemctl reload php8.4-fpm 2>/dev/null || systemctl restart php8.4-fpm
systemctl reload nginx
echo "Download node installed (main server: $MAIN_IP)."
