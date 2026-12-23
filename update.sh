#!/usr/bin/env bash
# MIDGARD — full source replacement; no database migrations.
set -Eeuo pipefail
umask 077

[[ $(id -u) == 0 ]] || { echo "Run as root."; exit 1; }
target=/var/www/html/wizwizxui-timebot
repo=https://github.com/Kazio1256/kzmbot.git
[[ -d "$target" && ! -L "$target" && -f "$target/baseInfo.php" && ! -L "$target/baseInfo.php" ]] || {
  echo "Existing bot/baseInfo.php not found or is a symlink; update aborted." >&2
  exit 1
}
for cmd in git php systemctl flock pgrep apache2ctl; do
  command -v "$cmd" >/dev/null || { echo "Missing command: $cmd" >&2; exit 1; }
done
exec 9>/run/lock/midgard-deploy.lock
flock -n 9 || { echo "Another deployment is running."; exit 1; }

echo "MIDGARD: full bot source update from GitHub (main branch)."
echo "Existing source files will be replaced; baseInfo.php, database and cron settings are preserved."
<<<<<<< HEAD
echo "No database migration will be performed. The managed half-hour backup schedule will be installed/updated."
=======
echo "No database migration or database backup will be performed."
>>>>>>> 0d6476313eb8d8b6493b19050a60a665a7157232
read -r -p "Continue? [y/N]: " answer
[[ "$answer" == [yY] ]] || exit 0

# Staging is private (root-only) and on the same filesystem as the live bot.
stage=$(mktemp -d /var/www/html/.midgard-stage.XXXXXXXX)
next="$stage/repo"
previous="$stage/previous"
apache_active=0
cron_active=0
pause_started=0
committed=0

cleanup() {
  local rc=$? retain_stage=0 rollback_ok=1
  trap - EXIT INT TERM
  set +e
  if ((rc != 0 && committed == 0)); then
    if [[ -d "$previous" ]]; then
      # Stop any restarted workers before returning the original source.
      if ((apache_active)); then systemctl stop apache2 || rollback_ok=0; fi
      if ((cron_active)); then systemctl stop cron || rollback_ok=0; fi
      if ((rollback_ok)); then
        if [[ -e "$target" ]]; then mv -- "$target" "$stage/failed" || rollback_ok=0; fi
        if ((rollback_ok)); then mv -- "$previous" "$target" || rollback_ok=0; fi
      fi
      if ((rollback_ok)); then
        echo "Update failed; original source restored." >&2
      else
        retain_stage=1
        echo "Automatic source rollback could not finish. Previous files: $previous" >&2
        echo "Check the live source before restarting the bot." >&2
      fi
    fi
    if ((pause_started && rollback_ok)); then
      if ((apache_active)); then systemctl start apache2 || echo "Check Apache service status." >&2; fi
      if ((cron_active)); then systemctl start cron || echo "Check cron service status." >&2; fi
    fi
  fi
  if ((retain_stage == 0)); then
    rm -rf -- "$stage" || echo "Could not remove private staging directory: $stage" >&2
  fi
  exit "$rc"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

# Download and check the new version before touching the live source.
git clone --depth 1 --branch main --single-branch "$repo" "$next"
<<<<<<< HEAD
for f in bot.php config.php settings/warnusers.php install/dbbackup.py install/setup-backup.sh; do
  [[ -s "$next/$f" ]] || { echo "Required source file missing: $f" >&2; exit 1; }
done
# Ensure required backup utilities are available; on standard installs they
# already come with the installed MySQL client and Python.
if [[ ! -x /usr/bin/python3 || ! -x /usr/bin/mysql || ! -x /usr/bin/mysqldump ]]; then
  apt-get update
  DEBIAN_FRONTEND=noninteractive apt-get install -y python3 mysql-client
fi
cp -- "$next/install/dbbackup.py" "$next/install/setup-backup.sh" "$stage/"
bash -n "$stage/setup-backup.sh"
python3 -c 'import pathlib,sys; p=pathlib.Path(sys.argv[1]); compile(p.read_bytes(),str(p),"exec")' "$stage/dbbackup.py"
=======
for f in bot.php config.php settings/warnusers.php; do
  [[ -s "$next/$f" ]] || { echo "Required source file missing: $f" >&2; exit 1; }
done
>>>>>>> 0d6476313eb8d8b6493b19050a60a665a7157232
rm -f -- "$next/baseInfo.php"
cp -- "$target/baseInfo.php" "$next/baseInfo.php"
echo "Checking PHP syntax..."
while IFS= read -r -d '' f; do
  php -l "$f" >/dev/null
done < <(find "$next" -type f -name '*.php' -print0)
apache2ctl configtest

# Read-only safety check using the installed bot credentials, not MySQL root.
# No password is printed or placed on a command line.
check_payments() {
  php -r '
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    try {
      require $argv[1];
      if (!isset($dbUserName,$dbPassword,$dbName)) throw new RuntimeException("Missing credentials");
      $db = new mysqli("localhost",$dbUserName,$dbPassword,$dbName);
      $r = $db->query("SELECT COUNT(*) FROM pays WHERE state IN (" . chr(39) . "processing" . chr(39) . "," . chr(39) . "sending_receipt" . chr(39) . ")");
      $n = (int)$r->fetch_row()[0];
      $db->close();
      if ($n !== 0) { fwrite(STDERR,"A payment is in progress. Try again after it completes.\n"); exit(2); }
    } catch (Throwable $e) { fwrite(STDERR,"Cannot verify payment state using baseInfo.php. Update aborted.\n"); exit(1); }
  ' "$next/baseInfo.php"
}
check_payments

# Exclude installation tools and git metadata from public runtime files.
# Never run install/migrate.sql again during ordinary code updates.
rm -rf -- "$next/.git" "$next/install" "$next/createDB.php" "$next/update.sh" "$next/wizwiz.sh" "$next/README.md"
chown -R www-data:www-data "$next"
chmod 640 "$next/baseInfo.php"

if systemctl is-active --quiet apache2; then apache_active=1; fi
if systemctl is-active --quiet cron; then cron_active=1; fi
pause_started=1
if ((cron_active)); then systemctl stop cron; fi
if ((apache_active)); then systemctl stop apache2; fi

# Allow already-running command-line jobs to exit before switching source.
for i in {1..120}; do
<<<<<<< HEAD
  if ! pgrep -f '([p]hp([0-9.]*)? .*wizwizxui-timebot/(settings/|bot[.]php)|[p]ython3 .*/usr/local/libexec/midgard/dbbackup[.]py)' >/dev/null; then break; fi
  sleep 1
done
if pgrep -f '([p]hp([0-9.]*)? .*wizwizxui-timebot/(settings/|bot[.]php)|[p]ython3 .*/usr/local/libexec/midgard/dbbackup[.]py)' >/dev/null; then
=======
  if ! pgrep -f '[p]hp([0-9.]*)? .*wizwizxui-timebot/(settings/|bot[.]php)' >/dev/null; then break; fi
  sleep 1
done
if pgrep -f '[p]hp([0-9.]*)? .*wizwizxui-timebot/(settings/|bot[.]php)' >/dev/null; then
>>>>>>> 0d6476313eb8d8b6493b19050a60a665a7157232
  echo "Bot CLI worker still active; update aborted." >&2; exit 1
fi
# Check the live credentials after stopping workers as well.
# Use the staged copy; no write to the database occurs.
check_payments

# Full replacement, not a merge: files absent in GitHub disappear from live code.
mv -- "$target" "$previous"
mv -- "$next" "$target"
if ((apache_active)); then systemctl start apache2; fi
if ((cron_active)); then systemctl start cron; fi
committed=1

<<<<<<< HEAD
# Only after the source switch succeeds, install the dedicated backup job.
# A failure here leaves the new functional bot in place, not a half-rollback.
if ! bash "$stage/setup-backup.sh"; then
  echo "Source updated, but backup schedule installation failed. Retry this update after reviewing the error." >&2
  exit 1
fi
=======
>>>>>>> 0d6476313eb8d8b6493b19050a60a665a7157232
echo "MIDGARD update complete. Source replaced; database and existing credentials preserved."
