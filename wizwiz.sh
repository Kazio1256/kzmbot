#!/usr/bin/env bash
# MIDGARD fresh installation on Ubuntu 22.04 / 24.04 with MySQL 8 and phpMyAdmin.
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]] || { echo "Run as root."; exit 1; }
target=/var/www/html/wizwizxui-timebot
[[ ! -e "$target" ]] || { echo "Bot already installed. Use update.sh."; exit 1; }
exec 9>/run/lock/midgard-deploy.lock
flock -n 9 || { echo "Another deployment is running."; exit 1; }
read -r -p 'Bot domain (without https://): ' domain
read -r -p 'SSL email: ' email
read -r -s -p 'Telegram bot token: ' token; echo
read -r -p 'Owner Telegram numeric ID: ' admin
[[ "$domain" =~ ^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?\.[A-Za-z]{2,}$ && "$email" =~ ^[^[:space:]@]+@[^[:space:]@]+$ && "$token" =~ ^[0-9]+:[A-Za-z0-9_-]+$ && "$admin" =~ ^[1-9][0-9]{0,18}$ ]] || { echo "Invalid input."; exit 1; }
apt-get update
DEBIAN_FRONTEND=noninteractive apt-get install -y apache2 libapache2-mod-php mysql-server php-cli php-mysql php-curl php-gd php-mbstring php-zip git curl openssl certbot python3-certbot-apache cron
mysql -e 'SELECT 1' >/dev/null
if mysql --batch --skip-column-names -e "SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME='wizwiz'" | grep -qx wizwiz; then
  echo "Database wizwiz already exists. Stop: use the updater instead."; exit 1
fi
# Install the Ubuntu phpMyAdmin package and configure Apache automatically.
# Basic database management does not need phpMyAdmin's optional config database.
# Use the existing bot MySQL account to log in; never change the root password.
echo "Installing phpMyAdmin..."
debconf-set-selections <<'DEBCONF'
phpmyadmin phpmyadmin/reconfigure-webserver multiselect apache2
phpmyadmin phpmyadmin/dbconfig-install boolean false
DEBCONF
DEBIAN_FRONTEND=noninteractive apt-get install -y phpmyadmin
# The Debian/Ubuntu package normally creates this Apache config link.
# Install it explicitly if the package did not create it.
if [[ ! -e /etc/apache2/conf-available/phpmyadmin.conf ]]; then
  [[ -r /etc/phpmyadmin/apache.conf ]] || { echo "phpMyAdmin Apache configuration missing." >&2; exit 1; }
  ln -s -- /etc/phpmyadmin/apache.conf /etc/apache2/conf-available/phpmyadmin.conf
fi
# Permit login only over HTTPS, including requests using another host or the
# server IP. Limit this requirement to the phpMyAdmin application directory.
a2enmod ssl
cat > /etc/apache2/conf-available/midgard-phpmyadmin-https.conf <<'PMA_CONF'
<Directory /usr/share/phpmyadmin>
    SSLRequireSSL
</Directory>
PMA_CONF
a2enconf phpmyadmin midgard-phpmyadmin-https
mkdir -p /var/www/html
stage=$(mktemp -d /var/www/.midgard-install.XXXXXXXX)
trap 'rm -rf -- "$stage"' EXIT
git clone --depth 1 https://github.com/Kazio1256/kzmbot.git "$stage/repo"
next="$stage/repo"
[[ -s "$next/install/schema.sql" ]]
while IFS= read -r -d '' f; do php -l "$f" >/dev/null; done < <(find "$next" -type f -name '*.php' -print0)
dbuser="midgard_$(openssl rand -hex 5)"
dbpass=$(openssl rand -hex 24)
mysql <<SQL
CREATE DATABASE wizwiz CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci;
CREATE USER '${dbuser}'@'localhost' IDENTIFIED BY '${dbpass}';
GRANT ALL PRIVILEGES ON wizwiz.* TO '${dbuser}'@'localhost';
SQL
# Use PHP's literal serializer to create the local private configuration.
MIDGARD_DBUSER="$dbuser" MIDGARD_DBPASS="$dbpass" MIDGARD_TOKEN="$token" MIDGARD_DOMAIN="$domain" MIDGARD_ADMIN="$admin" php -r '
$vars=["botToken"=>getenv("MIDGARD_TOKEN"),"dbUserName"=>getenv("MIDGARD_DBUSER"),"dbPassword"=>getenv("MIDGARD_DBPASS"),"dbName"=>"wizwiz","botUrl"=>"https://".getenv("MIDGARD_DOMAIN")."/wizwizxui-timebot/","admin"=>(int)getenv("MIDGARD_ADMIN")];
$out="<?php\n"; foreach($vars as $k=>$v)$out.="$".$k." = ".var_export($v,true).";\n"; if(file_put_contents($argv[1],$out)===false)exit(1);
' "$next/baseInfo.php"
php "$next/createDB.php"
rm -rf -- "$next/.git" "$next/install" "$next/createDB.php" "$next/update.sh" "$next/wizwiz.sh" "$next/README.md"
chown -R www-data:www-data "$next"
chmod 640 "$next/baseInfo.php"
mv -- "$next" "$target"
vhost="/etc/apache2/sites-available/midgard-${domain}.conf"
[[ ! -e "$vhost" ]] || { echo "Apache vhost already exists; configure SSL manually."; exit 1; }
cat > "$vhost" <<CONF
<VirtualHost *:80>
    ServerName ${domain}
    DocumentRoot /var/www/html
    <Directory /var/www/html/wizwizxui-timebot>
        Options -Indexes
        Require all granted
        <Files "baseInfo.php">
            Require all denied
        </Files>
    </Directory>
</VirtualHost>
CONF
a2ensite "midgard-${domain}.conf"
apache2ctl configtest
systemctl enable --now apache2 cron
systemctl reload apache2
certbot --apache -d "$domain" --agree-tos -m "$email" --non-interactive --redirect
# Direct CLI jobs run under the same account as PHP, every minute.
cronfile=/etc/cron.d/midgard
[[ ! -e "$cronfile" ]] || { echo "Cron file already exists; review it manually."; exit 1; }
for job in messagewizwiz rewardReport warnusers gift2all; do
  printf '* * * * * www-data cd %s && /usr/bin/php %s/settings/%s.php >/dev/null 2>&1\n' "$target" "$target" "$job"
done > "$cronfile"
chmod 644 "$cronfile"
# Check Telegram response without printing the bot token.
MIDGARD_TOKEN="$token" MIDGARD_DOMAIN="$domain" php -r '
$c=curl_init("https://api.telegram.org/bot".getenv("MIDGARD_TOKEN")."/setWebhook");
curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query(["url"=>"https://".getenv("MIDGARD_DOMAIN")."/wizwizxui-timebot/bot.php"]),CURLOPT_TIMEOUT=>30]);
$r=json_decode(curl_exec($c)?: "",true); curl_close($c); if(empty($r["ok"])){fwrite(STDERR,"Webhook setup failed. Check token, DNS and HTTPS.\n");exit(1);}
'
unset token dbpass
echo "MIDGARD installed. Open /start as the owner and set your Marzban server, payment card and plans."
echo "phpMyAdmin: https://${domain}/phpmyadmin/"
echo "Log in using the bot database username/password stored privately in $target/baseInfo.php."
