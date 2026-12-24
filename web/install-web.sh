#!/usr/bin/env bash
# Optional additive installation for the existing MIDGARD project.
set -Eeuo pipefail
umask 077
domain=midgard.mristore.ir
root=/var/www/html/wizwizxui-timebot
confdir=/etc/midgard-web
vhost=/etc/apache2/sites-available/midgard-web-${domain}.conf
[[ $(id -u) == 0 ]] || { echo 'Run as root.' >&2; exit 1; }
[[ $# -le 1 ]] || { echo 'Usage: install-web.sh [SSL email]'; exit 1; }
if [[ ${MIDGARD_FRESH_INSTALL:-0} != 1 ]]; then
    exec 9>/run/lock/midgard-deploy.lock
    flock -n 9 || { echo 'Deployment in progress.'; exit 1; }
fi
for cmd in php apache2ctl a2ensite a2dissite certbot systemctl; do command -v "$cmd" >/dev/null || { echo "Missing $cmd"; exit 1; }; done
[[ -f "$root/baseInfo.php" && -f "$root/web/public/index.php" && -f "$root/web/shared.php" && -f "$root/web/schema.sql" ]] || { echo 'Install the matching full MIDGARD source before enabling web.'; exit 1; }
[[ ! -e "$vhost" && ! -e "$confdir/config.php" ]] || { echo 'Web configuration already exists. Do not overwrite; update the project instead.'; exit 1; }
if apache2ctl -S 2>/dev/null | grep -Fq "$domain"; then echo 'Domain already exists in Apache. Review manually.'; exit 1; fi
email="${1:-}"
if [[ -z "$email" ]]; then read -r -p 'SSL email: ' email; fi
[[ "$email" =~ ^[^[:space:]@]+@[^[:space:]@]+\.[^[:space:]@]+$ ]] || { echo 'Invalid SSL email'; exit 1; }
echo "Preparing https://$domain with existing database and bot. DNS must already point to this server."
while IFS= read -r -d '' f; do php -l "$f" >/dev/null; done < <(find "$root/web" -type f -name '*.php' -print0)
# Use the existing bot account. Never expose token, credentials or customer data.
botname=$(php -r '
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
  require $argv[1]."/config.php";
  $res=bot("getMe");
  $name=$res->result->username??"";
  if(!preg_match("/^[A-Za-z0-9_]{5,32}$/D",$name))throw new RuntimeException("getMe failed");

  echo $name;
} catch(Throwable $e){fwrite(STDERR,"Web database/Telegram preflight failed.\n");exit(1);}
' "$root")
[[ "$botname" =~ ^[A-Za-z0-9_]{5,32}$ ]] || exit 1
php "$root/web/migrate.php"
completed=0
cleanup() {
  local rc=$?
  if ((completed==0)); then
      rm -f -- "$confdir/config.php"
      a2dissite "$(basename "$vhost")" >/dev/null 2>&1 || true
      rm -f -- "$vhost"
      apache2ctl configtest >/dev/null 2>&1 && systemctl reload apache2 || true
      echo 'Web not enabled. Existing bot and database preserved; additive login table may remain.' >&2
  fi
  exit "$rc"
}
trap cleanup EXIT
install -d -o root -g www-data -m 0750 "$confdir"
cat > "$vhost" <<CONF
<VirtualHost *:80>
    ServerName $domain
    DocumentRoot $root/web/public
    <Directory "$root/web/public">
        Options -Indexes -ExecCGI
        AllowOverride None
        Require all granted
    </Directory>
    <LocationMatch "^/phpmyadmin(?:/|\$)">
        Require all denied
    </LocationMatch>
</VirtualHost>
CONF
a2ensite "$(basename "$vhost")" >/dev/null
apache2ctl configtest
systemctl reload apache2
# Webroot ACME challenge avoids Certbot rewriting the existing bot vhosts.
certbot certonly --webroot -w "$root/web/public" -d "$domain" --agree-tos -m "$email" --non-interactive --keep-until-expiring
certdir="/etc/letsencrypt/live/$domain"
[[ -s "$certdir/fullchain.pem" && -s "$certdir/privkey.pem" ]]
cat > "$vhost" <<CONF
<VirtualHost *:80>
    ServerName $domain
    DocumentRoot $root/web/public
    RewriteEngine On
    RewriteCond %{REQUEST_URI} !^/\.well-known/acme-challenge/
    RewriteRule ^ https://$domain%{REQUEST_URI} [R=301,L,NE]
    <Directory "$root/web/public">
        Options -Indexes -ExecCGI
        AllowOverride None
        Require all granted
    </Directory>
    <LocationMatch "^/phpmyadmin(?:/|\$)">
        Require all denied
    </LocationMatch>
</VirtualHost>
<VirtualHost *:443>
    ServerName $domain
    DocumentRoot $root/web/public
    DirectoryIndex index.php
    LimitRequestBody 6291456
    <IfModule php_module>
        php_value upload_max_filesize 5M
        php_value post_max_size 6M
    </IfModule>
    SSLEngine on
    SSLCertificateFile $certdir/fullchain.pem
    SSLCertificateKeyFile $certdir/privkey.pem
    <Directory "$root/web/public">
        Options -Indexes -ExecCGI
        AllowOverride None
        Require all granted
    </Directory>
    <LocationMatch "^/phpmyadmin(?:/|\$)">
        Require all denied
    </LocationMatch>
    ErrorLog \${APACHE_LOG_DIR}/midgard-web-error.log
    CustomLog \${APACHE_LOG_DIR}/midgard-web-access.log combined
</VirtualHost>
CONF
a2enmod ssl rewrite >/dev/null
apache2ctl configtest
# Only enable the login hook after the TLS configuration is valid.
printf '<?php return ["host"=>"%s","bot"=>"%s"];\n' "$domain" "$botname" > "$confdir/config.php"
chown root:www-data "$confdir/config.php"; chmod 0640 "$confdir/config.php"
systemctl reload apache2
completed=1
echo "MIDGARD WEB enabled: https://$domain"
