#!/usr/bin/env bash
# Install/update only MIDGARD's managed half-hour backup job.
set -Eeuo pipefail
umask 077
[[ $(id -u) == 0 ]] || { echo "Run backup setup as root." >&2; exit 1; }
source_dir=$(CDPATH= cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
source_file="$source_dir/dbbackup.py"
runner_dir=/usr/local/libexec/midgard
data_dir=/var/lib/midgard/backup
cronfile=/etc/cron.d/midgard-backup
for cmd in /usr/bin/python3 /usr/bin/php /usr/bin/mysql /usr/bin/mysqldump; do
  [[ -x "$cmd" ]] || { echo "Backup requires $cmd." >&2; exit 1; }
done
[[ -s "$source_file" ]] || { echo "Backup runner missing." >&2; exit 1; }
# Check without executing the source or creating __pycache__ under the repo.
python3 -c 'import pathlib,sys; p=pathlib.Path(sys.argv[1]); compile(p.read_bytes(),str(p),"exec")' "$source_file"
for path in /usr/local/libexec/midgard /var/lib/midgard "$data_dir" "$cronfile"; do
  [[ ! -L "$path" ]] || { echo "Unsafe backup path: $path" >&2; exit 1; }
done
install -d -o root -g root -m 0755 "$runner_dir" /var/lib/midgard
install -d -o www-data -g www-data -m 0700 "$data_dir"
runner_tmp=$(mktemp "$runner_dir/.dbbackup.XXXXXXXX")
cron_tmp=''
cleanup() { rm -f -- "$runner_tmp"; [[ -z "$cron_tmp" ]] || rm -f -- "$cron_tmp"; }
trap cleanup EXIT
# Replace only this private runner and its dedicated cron.d file. Current
# report/expiry/broadcast cron entries and user crontabs remain unchanged.
install -o root -g root -m 0644 "$source_file" "$runner_tmp"
mv -f -- "$runner_tmp" "$runner_dir/dbbackup.py"
cron_tmp=$(mktemp /etc/cron.d/.midgard-backup.XXXXXXXX)
printf '%s\n' '*/30 * * * * www-data /usr/bin/python3 /usr/local/libexec/midgard/dbbackup.py' > "$cron_tmp"
chown root:root "$cron_tmp"
chmod 0644 "$cron_tmp"
mv -f -- "$cron_tmp" "$cronfile"
cron_tmp=''
if ! systemctl is-active --quiet cron; then echo "Warning: cron is not active; backup schedule is installed but will not run until cron is started." >&2; fi
echo "MIDGARD: private revenue-channel SQL backup scheduled every 30 minutes."
