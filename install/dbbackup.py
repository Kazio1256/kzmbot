#!/usr/bin/env python3
"""MIDGARD: raw MySQL backup to the already configured private revenue channel."""
import fcntl
import http.client
import json
import os
import re
import secrets
import shutil
import stat
import subprocess
import sys
import syslog
import tempfile
from datetime import datetime
from pathlib import Path
from urllib.parse import urlencode
from zoneinfo import ZoneInfo

CONFIG = Path("/var/www/html/wizwizxui-timebot/baseInfo.php")
WORKDIR = Path("/var/lib/midgard/backup")
MAX_BYTES = 49_000_000  # Telegram cloud Bot API sends documents up to 50 MB.
PHP = "/usr/bin/php"
MYSQL = "/usr/bin/mysql"
DUMP = "/usr/bin/mysqldump"
CHANNEL_PATTERN = re.compile(r"-100[0-9]{5,16}\Z")
TOKEN_PATTERN = re.compile(r"[0-9]+:[A-Za-z0-9_-]+\Z")


class BackupError(Exception):
    """Fixed diagnostic message; never include connection credentials."""


def log(priority, message):
    syslog.syslog(priority, message)


def get_config():
    code = (
        'require $argv[1]; echo json_encode(["user"=>$dbUserName??null,'
        '"password"=>$dbPassword??null,"database"=>$dbName??null,'
        '"token"=>$botToken??null], JSON_THROW_ON_ERROR);'
    )
    try:
        p = subprocess.run(
            [PHP, "-r", code, str(CONFIG)],
            stdout=subprocess.PIPE,
            stderr=subprocess.DEVNULL,
            check=True,
            timeout=10,
        )
        cfg = json.loads(p.stdout)
        if (
            not isinstance(cfg, dict)
            or cfg.get("database") != "wizwiz"
            or not isinstance(cfg.get("user"), str)
            or not cfg["user"]
            or not isinstance(cfg.get("password"), str)
            or not isinstance(cfg.get("token"), str)
            or not TOKEN_PATTERN.fullmatch(cfg["token"])
        ):
            raise ValueError()
        return cfg
    except (OSError, ValueError, subprocess.SubprocessError) as exc:
        raise BackupError("Cannot read valid bot database credentials.") from exc


def mysql_option(value):
    if "\x00" in value:
        raise BackupError("Invalid database credential.")
    escaped = (
        value.replace("\\", "\\\\").replace('"', '\\"')
        .replace("\n", "\\n").replace("\r", "\\r")
        .replace("\t", "\\t").replace("\b", "\\b")
    )
    return '"' + escaped + '"'


def prepare_client(work, cfg):
    f = work / "client.cnf"
    f.write_text(
        "[client]\nhost=localhost\nuser=" + mysql_option(cfg["user"])
        + "\npassword=" + mysql_option(cfg["password"]) + "\n",
        encoding="utf-8",
    )
    f.chmod(0o600)
    env = os.environ.copy()
    # Ignore any saved ~/.mylogin.cnf so the existing bot account is used.
    env["MYSQL_TEST_LOGIN_FILE"] = str(work / "no-login.cnf")
    env.pop("MYSQL_PWD", None)
    return ["--defaults-file=" + str(f)], env


def get_channel(args, env):
    sql = "SELECT value FROM setting WHERE type='BOT_STATES' ORDER BY id DESC LIMIT 1"
    try:
        p = subprocess.run(
            [MYSQL, *args, "--batch", "--skip-column-names", "--raw",
             "--default-character-set=utf8mb4", "wizwiz", "-e", sql],
            stdout=subprocess.PIPE,
            stderr=subprocess.DEVNULL,
            env=env,
            timeout=15,
            check=True,
        )
        state = json.loads(p.stdout)
        channel = str(state.get("rewardChannel") or "").strip()
    except (OSError, ValueError, AttributeError, subprocess.SubprocessError) as exc:
        raise BackupError("Cannot read revenue-channel settings.") from exc
    if not CHANNEL_PATTERN.fullmatch(channel):
        raise BackupError("No valid private revenue-channel ID configured; backup not sent.")
    return channel


def telegram(token, method, fields, file=None):
    """Send via HTTPS; keep token out of command-line arguments and logs."""
    con = http.client.HTTPSConnection("api.telegram.org", timeout=60 if file else 12)
    path = "/bot" + token + "/" + method
    try:
        if file is None:
            payload = urlencode(fields).encode("utf-8")
            con.request("POST", path, body=payload,
                        headers={"Content-Type": "application/x-www-form-urlencoded"})
        else:
            boundary = "midgard_" + secrets.token_hex(16)
            parts = []
            for name, value in fields.items():
                parts.append(
                    (f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n'
                     f'{value}\r\n').encode("utf-8")
                )
            parts.append(
                (f'--{boundary}\r\nContent-Disposition: form-data; name="document"; '
                 f'filename="{file.name}"\r\nContent-Type: application/sql\r\n\r\n').encode("ascii")
            )
            prefix = b"".join(parts)
            suffix = f"\r\n--{boundary}--\r\n".encode("ascii")
            size = file.stat().st_size
            if not 0 < size <= MAX_BYTES:
                raise BackupError("SQL dump is empty or above the Telegram document size limit.")
            con.putrequest("POST", path)
            con.putheader("Content-Type", "multipart/form-data; boundary=" + boundary)
            con.putheader("Content-Length", str(len(prefix) + size + len(suffix)))
            con.endheaders()
            con.send(prefix)
            with file.open("rb") as stream:
                while chunk := stream.read(1024 * 1024):
                    con.send(chunk)
            con.send(suffix)
        reply = con.getresponse()
        payload = reply.read(1024 * 1024)
        result = json.loads(payload)
        if reply.status != 200 or not isinstance(result, dict) or result.get("ok") is not True:
            raise BackupError(method + " failed or permission was denied.")
        return result.get("result")
    except (OSError, ValueError, http.client.HTTPException) as exc:
        raise BackupError(method + " delivery not confirmed; no automatic retry this slot.") from exc
    finally:
        con.close()


def verify_private(token, channel):
    chat = telegram(token, "getChat", {"chat_id": channel})
    if (
        not isinstance(chat, dict)
        or chat.get("type") != "channel"
        or str(chat.get("id")) != channel
        or chat.get("username")
        or chat.get("active_usernames")
    ):
        raise BackupError("Revenue channel is not verified private; backup not sent.")


def create_dump(args, env, file):
    # The installed bot account needs access only to wizwiz.*; no global PROCESS
    # or global GTID privileges. All current application tables are InnoDB.
    cmd = [
        DUMP, *args, "--single-transaction", "--quick", "--skip-lock-tables",
        "--no-tablespaces", "--set-gtid-purged=OFF", "--column-statistics=0",
        "--default-character-set=utf8mb4", "--hex-blob", "wizwiz",
    ]
    try:
        with file.open("wb") as stream:
            subprocess.run(cmd, stdout=stream, stderr=subprocess.DEVNULL, env=env,
                           timeout=70, check=True)
    except (OSError, subprocess.SubprocessError) as exc:
        raise BackupError("mysqldump failed; incomplete SQL was not sent.") from exc
    if not 0 < file.stat().st_size <= MAX_BYTES:
        raise BackupError("SQL dump is empty or above the Telegram document size limit.")


def run_backup():
    os.umask(0o077)
    if (
        not WORKDIR.is_dir()
        or WORKDIR.is_symlink()
        or WORKDIR.stat().st_uid != os.geteuid()
        or stat.S_IMODE(WORKDIR.stat().st_mode) & 0o077
    ):
        raise BackupError("Private backup directory missing or has incorrect permissions.")
    fd = os.open(WORKDIR / "backup.lock", os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW, 0o600)
    with os.fdopen(fd, "w") as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            log(syslog.LOG_INFO, "Previous backup still running; skipped.")
            return
        # The lock also protects removal of temporary files left by a killed job.
        for path in WORKDIR.iterdir():
            if re.fullmatch(r"job-[A-Za-z0-9_-]+", path.name) and not path.is_symlink() and path.is_dir():
                shutil.rmtree(path)
        with tempfile.TemporaryDirectory(prefix="job-", dir=WORKDIR) as tmp:
            work = Path(tmp)
            cfg = get_config()
            args, env = prepare_client(work, cfg)
            channel = get_channel(args, env)
            verify_private(cfg["token"], channel)
            now = datetime.now(ZoneInfo("Asia/Tehran"))
            filename = "MIDGARD-wizwiz-" + now.strftime("%Y-%m-%d_%H-%M-%S") + ".sql"
            file = work / filename
            create_dump(args, env, file)
            # In case the configured recipient changed while dumping, fail closed.
            if get_channel(args, env) != channel:
                raise BackupError("Revenue-channel setting changed; backup not sent.")
            verify_private(cfg["token"], channel)
            caption = ("🗄 بکاپ خودکار دیتابیس MIDGARD\n"
                       + "🕒 " + now.strftime("%Y-%m-%d %H:%M:%S") + " (تهران)\n"
                       + "📄 SQL | " + f"{file.stat().st_size / 1024 / 1024:.2f} MB")
            telegram(cfg["token"], "sendDocument", {"chat_id": channel, "caption": caption}, file)
            log(syslog.LOG_INFO, "Database backup sent successfully to the verified private revenue channel.")


def main():
    syslog.openlog("midgard-backup", syslog.LOG_PID, syslog.LOG_USER)
    try:
        run_backup()
        return 0
    except BackupError as exc:
        log(syslog.LOG_WARNING, str(exc))
        return 1
    except Exception:
        # Never log tracebacks, raw subprocess errors, URLs, credentials or SQL.
        log(syslog.LOG_ERR, "Unexpected backup error; no further delivery attempted.")
        return 1


if __name__ == "__main__":
    sys.exit(main())
