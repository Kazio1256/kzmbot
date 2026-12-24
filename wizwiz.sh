#!/usr/bin/env bash
# MIDGARD fresh installation on Ubuntu 22.04 / 24.04 with MySQL 8 and phpMyAdmin.
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]] || { echo "Run as root."; exit 1; }
target=/var/www/html/wizwizxui-timebot
mode="${1:-}"
[[ $# -le 1 && ( -z "$mode" || "$mode" == --change-db-login || "$mode" == --with-web ) ]] || {
  echo "Usage: wizwiz.sh [--change-db-login|--with-web]" >&2; exit 1;
}
exec 9>/run/lock/midgard-deploy.lock
flock -n 9 || { echo "Another deployment is running."; exit 1; }

# Database credentials are chosen by the operator. Read them without echoing
# passwords, and quote SQL strings with NO_BACKSLASH_ESCAPES for this session.
read_db_credentials() {
  local confirmation
  while true; do
    read -r -p 'MySQL username (3-32 letters/digits/underscore): ' dbuser
    if [[ "$dbuser" =~ ^[A-Za-z0-9_]{3,32}$ && ! "${dbuser,,}" =~ ^(root|mysql|phpmyadmin|information_schema|performance_schema|sys)$ ]]; then break; fi
    echo "Choose a non-system MySQL username, 3-32 letters/digits/underscore." >&2
  done
  while true; do
    IFS= read -r -s -p 'MySQL password (at least 12 characters): ' dbpass; echo
    IFS= read -r -s -p 'Confirm MySQL password: ' confirmation; echo
    if [[ "$dbpass" == "$confirmation" && ${#dbpass} -ge 12 && ${#dbpass} -le 128 && "$dbpass" != *$'\r'* && "$dbpass" != *$'\n'* && "$dbpass" != *$'\t'* ]]; then break; fi
    echo "Passwords must match and be 12-128 characters (no tabs or line breaks)." >&2
  done
  dbpass_sql="${dbpass//\'/\'\'}"
}
check_db_username_available() {
  local count
  count=$(mysql --batch --skip-column-names -e "SELECT COUNT(*) FROM mysql.user WHERE User='$dbuser'")
  [[ "$count" == 0 ]] || { echo "That MySQL username already exists. Choose a new username." >&2; exit 1; }
}
create_db_account() {
  mysql --binary-mode --default-character-set=utf8mb4 <<SQL
SET SESSION sql_mode='NO_BACKSLASH_ESCAPES';
CREATE USER '${dbuser}'@'localhost' IDENTIFIED BY '${dbpass_sql}';
SQL
}
grant_bot_db() {
  mysql -e "GRANT ALL PRIVILEGES ON wizwiz.* TO '${dbuser}'@'localhost';"
}

# Existing installs: create and verify a NEW account, then atomically replace
# only the two credential assignments. Never drop or replace the database.
change_db_login() {
  local config="$target/baseInfo.php" old_user rotation_stage
  [[ -f "$config" && ! -L "$config" ]] || { echo "Installed bot configuration not found." >&2; exit 1; }
  mysql -e 'SELECT 1' >/dev/null || { echo "MySQL root socket login failed. No changes made." >&2; exit 1; }
  old_user=$(php -r 'require $argv[1]; if (($dbName??"")!=="wizwiz" || !isset($dbUserName) || !is_string($dbUserName) || $dbUserName==="") exit(1); echo $dbUserName;' "$config")
  [[ "$old_user" =~ ^[A-Za-z0-9_]{1,32}$ ]] || { echo "Unexpected existing database account. No changes made." >&2; exit 1; }
  echo "MIDGARD — change database login (no data will be removed)."
  echo "Current MySQL account: $old_user"
  echo "Choose a different username; the old account will remain until you verify the new one."
  read_db_credentials
  [[ "$dbuser" != "$old_user" ]] || { echo "Choose a different username. No changes made." >&2; exit 1; }
  check_db_username_available
  rotation_stage=$(mktemp -d /var/www/html/.midgard-db-login.XXXXXXXX)
  # EXIT runs outside this function's local scope; use an explicit cleanup
  # function with the needed values passed as arguments.
  rotation_cleanup() {
    local rc=$? st="$1" should_drop="$2" name="$3"
    trap - EXIT
    set +e
    if [[ "$should_drop" == yes ]]; then
      mysql -e "DROP USER IF EXISTS '${name}'@'localhost';" || echo "Check the unused new account manually." >&2
    fi
    rm -rf -- "$st"
    exit "$rc"
  }
  # The stage path and username contain no secret. Traps are refreshed as
  # ownership of the new account changes. NEVER drop it after switching config.
  trap "rotation_cleanup '$rotation_stage' no '$dbuser'" EXIT
  cp -p -- "$config" "$rotation_stage/baseInfo.php"
  MIDGARD_DBUSER="$dbuser" MIDGARD_DBPASS="$dbpass" php -r '
    $file=$argv[1];
    $source=file_get_contents($file);
    if ($source===false) exit(1);
    foreach (["dbUserName"=>getenv("MIDGARD_DBUSER"), "dbPassword"=>getenv("MIDGARD_DBPASS")] as $key=>$value) {
        $pattern="~^[ \t]*".preg_quote("$".$key,"~")."[ \t]*=[^\r\n]*;[ \t]*$~m";
        $source=preg_replace_callback($pattern,static fn()=>"$".$key." = ".var_export($value,true).";",$source,-1,$count);
        if ($source===null || $count!==1) { fwrite(STDERR,"Cannot safely edit the existing configuration.\n"); exit(1); }
    }
    if (file_put_contents($file,$source)===false) exit(1);
  ' "$rotation_stage/baseInfo.php"
  php -l "$rotation_stage/baseInfo.php" >/dev/null
  create_db_account
  trap "rotation_cleanup '$rotation_stage' yes '$dbuser'" EXIT
  grant_bot_db
  php -r '
    require $argv[1];
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    try {
      $db=new mysqli("localhost",$dbUserName,$dbPassword,$dbName);
      $db->query("SELECT 1 FROM users LIMIT 1");
      $db->query("SELECT 1 FROM pays LIMIT 1");
      $db->close();
    } catch (Throwable $e) { fwrite(STDERR,"New database account failed verification; original config preserved.\n"); exit(1); }
  ' "$rotation_stage/baseInfo.php"
  # Both accounts now work. Keep the new account even if an atomic rename fails.
  trap "rotation_cleanup '$rotation_stage' no '$dbuser'" EXIT
  mv -f -- "$rotation_stage/baseInfo.php" "$config"
  unset dbpass dbpass_sql
  if ! apache2ctl configtest || ! systemctl reload apache2; then
    echo "New login saved; check Apache status and reload it manually." >&2
    exit 1
  fi
  echo "Database login changed successfully. New username: $dbuser"
  echo "Log in to phpMyAdmin using the password you entered."
  echo "Previous account $old_user is still active temporarily. Verify bot, phpMyAdmin and checkout, then remove it only if no service uses it."
}
if [[ "$mode" == --change-db-login ]]; then
  change_db_login
  exit 0
fi
[[ ! -e "$target" ]] || { echo "Bot already installed. Use update.sh or --change-db-login."; exit 1; }
read -r -p 'Bot domain (without https://): ' domain
read -r -p 'SSL email: ' email
read -r -s -p 'Telegram bot token: ' token; echo
read -r -p 'Owner Telegram numeric ID: ' admin
[[ "$domain" =~ ^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?\.[A-Za-z]{2,}$ && "$email" =~ ^[^[:space:]@]+@[^[:space:]@]+$ && "$token" =~ ^[0-9]+:[A-Za-z0-9_-]+$ && "$admin" =~ ^[1-9][0-9]{0,18}$ ]] || { echo "Invalid input."; exit 1; }
read_db_credentials
apt-get update
DEBIAN_FRONTEND=noninteractive apt-get install -y apache2 libapache2-mod-php mysql-server mysql-client python3 php-cli php-mysql php-curl php-gd php-mbstring php-zip git curl openssl certbot python3-certbot-apache cron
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
[[ -s "$next/install/schema.sql" && -s "$next/install/dbbackup.py" && -s "$next/install/setup-backup.sh" ]]
cp -- "$next/install/dbbackup.py" "$next/install/setup-backup.sh" "$stage/"
bash -n "$stage/setup-backup.sh"
python3 -c 'import pathlib,sys; p=pathlib.Path(sys.argv[1]); compile(p.read_bytes(),str(p),"exec")' "$stage/dbbackup.py"
while IFS= read -r -d '' f; do php -l "$f" >/dev/null; done < <(find "$next" -type f -name '*.php' -print0)
check_db_username_available
create_db_account
mysql -e 'CREATE DATABASE wizwiz CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci;'
grant_bot_db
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
unset token dbpass dbpass_sql
bash "$stage/setup-backup.sh"
echo "MIDGARD installed. Open /start as the owner and set your Marzban server, payment card and plans."
echo "phpMyAdmin: https://${domain}/phpmyadmin/"
echo "Log in using the MySQL username and password you chose during setup."

# Optional storefront, after the bot is fully installed.
if [[ "$mode" == --with-web ]]; then
  MIDGARD_FRESH_INSTALL=1 bash "$target/web/install-web.sh" "$email"
fi
