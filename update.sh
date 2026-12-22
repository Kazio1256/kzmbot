#!/usr/bin/env bash
# MIDGARD — update the existing deployment and database in place.
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]] || { echo "Run as root."; exit 1; }
target=/var/www/html/wizwizxui-timebot
repo=https://github.com/Kazio1256/kzmbot.git
[[ -f "$target/baseInfo.php" ]] || { echo "Existing baseInfo.php not found; use the installer only for a new bot."; exit 1; }
exec 9>/run/lock/midgard-deploy.lock
flock -n 9 || { echo "Another deployment is running."; exit 1; }
for cmd in git php mysql systemctl; do command -v "$cmd" >/dev/null || { echo "Missing command: $cmd"; exit 1; }; done
echo "MIDGARD: Marzban-only update, including irreversible database cleanup."
echo "This update assumes you already have a verified database and code backup."
echo "Apache and cron will be paused briefly. No new database backup will be created."
read -r -p "Continue? [y/N]: " answer
[[ "$answer" == [yY] ]] || exit 0
stage=$(mktemp -d /var/www/html/.midgard-stage.XXXXXXXX)
# Keep staged files outside the public target and not readable by Apache.
old=''
maintenance=0
apache_active=0
cron_active=0
cleanup() {
  result=$?
  trap - EXIT
  if ((result != 0)); then
    if ((maintenance == 1)); then
      echo "Database migration or deployment did not finish. Do NOT start the old bot against a partly migrated database."
      echo "Apache/cron remain paused. Review the error and restore your existing backup or complete migration before restarting them."
      [[ -z "$old" ]] || echo "Previous source directory: $old"
    else
      ((apache_active == 0)) || systemctl start apache2 || true
      ((cron_active == 0)) || systemctl start cron || true
    fi
  fi
  [[ -z "$stage" ]] || rm -rf -- "$stage"
  exit "$result"
}
trap cleanup EXIT
git clone --depth 1 "$repo" "$stage/repo"
next="$stage/repo"
[[ -s "$next/install/migrate.sql" && -s "$next/install/schema.sql" && -f "$next/bot.php" ]] || { echo "Migration or source missing in GitHub."; exit 1; }
while IFS= read -r -d '' f; do php -l "$f" >/dev/null; done < <(find "$next" -type f -name '*.php' -print0)
cp -- "$target/baseInfo.php" "$next/baseInfo.php"
php -l "$next/baseInfo.php" >/dev/null
db=$(php -r 'require $argv[1]; if(!isset($dbName)||!preg_match("/^[A-Za-z0-9_]+$/D",$dbName))exit(1); echo $dbName;' "$next/baseInfo.php")
[[ -n "$db" ]] || exit 1
# Reuse the installed bot database account, including legacy WizWiz installations
# whose MySQL root account requires a password. Credentials stay in the private
# staging directory (umask 077); no password is passed in command-line arguments.
client_cnf="$stage/mysql-client.cnf"
php -r '
require $argv[1];
if (!isset($dbUserName,$dbPassword) || !is_string($dbUserName) || $dbUserName === "" || !is_string($dbPassword)) {
    fwrite(STDERR,"Database credentials missing in baseInfo.php.\n"); exit(1);
}
function midgardCnfValue(string $value): string {
    if (strpos($value, "\0") !== false) { fwrite(STDERR,"Invalid database credential.\n"); exit(1); }
    return "\"" . strtr($value, ["\\"=>"\\\\", "\""=>"\\\"", "\n"=>"\\n", "\r"=>"\\r", "\t"=>"\\t", "\x08"=>"\\b"]) . "\"";
}
echo "[client]\nhost=localhost\nuser=".midgardCnfValue($dbUserName)."\npassword=".midgardCnfValue($dbPassword)."\n";
' "$next/baseInfo.php" > "$client_cnf"
chmod 600 "$client_cnf"
# MySQL 8.0 may read ~/.mylogin.cnf even with --defaults-file. Isolate that
# lookup so any saved root login never overrides the installed bot account.
db_mysql() {
  MYSQL_TEST_LOGIN_FILE="$stage/no-login.cnf" mysql --defaults-file="$client_cnf" "$@"
}
db_mysql --batch --skip-column-names "$db" -e 'SELECT 1' >/dev/null || {
  echo "Could not authenticate using the database account in baseInfo.php. No database or live source changes made." >&2
  exit 1
}
echo "Database authentication OK (existing bot database account)."
db_mysql --batch --skip-column-names "$db" -e "SELECT COUNT(*) FROM pays WHERE state IN ('processing','sending_receipt')" | grep -qx '0' || { echo "An invoice is in progress; wait for resolution."; exit 1; }
if systemctl is-active --quiet apache2; then apache_active=1; fi
if systemctl is-active --quiet cron; then cron_active=1; fi
((cron_active == 0)) || systemctl stop cron
((apache_active == 0)) || systemctl stop apache2
# Also ensure running CLI maintenance scripts have actually exited.
for i in {1..120}; do
  if ! pgrep -f '[p]hp .*wizwizxui-timebot/(settings/|bot\.php)' >/dev/null; then break; fi
  sleep 1
done
if pgrep -f '[p]hp .*wizwizxui-timebot/(settings/|bot\.php)' >/dev/null; then
  echo "Bot CLI worker still active; update aborted."; exit 1
fi
db_mysql --batch --skip-column-names "$db" -e "SELECT COUNT(*) FROM pays WHERE state IN ('processing','sending_receipt')" | grep -qx '0' || { echo "An invoice is in progress; update aborted."; exit 1; }
maintenance=1
db_mysql "$db" < "$next/install/migrate.sql"
# Deployment contains only runtime files; no public database script or git metadata.
rm -rf -- "$next/.git" "$next/install" "$next/createDB.php" "$next/update.sh" "$next/wizwiz.sh" "$next/README.md"
chown -R www-data:www-data "$next"
chmod 640 "$next/baseInfo.php"
# Move existing code out of the webroot, then switch to the new source.
old=$(mktemp -d /var/www/.midgard-old.XXXXXXXX)
mv -- "$target" "$old/source"
mv -- "$next" "$target"
apache2ctl configtest
((apache_active == 0)) || systemctl start apache2
((cron_active == 0)) || systemctl start cron
maintenance=0
rm -rf -- "$old"
old=''
echo "MIDGARD update complete. Existing credentials, database settings and cron configuration preserved."
