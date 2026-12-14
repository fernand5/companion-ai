#!/usr/bin/env bash
# Restores an encrypted backup into a throwaway MySQL server and checks it. Never touches any
# existing database: it starts its own server, with no network, and deletes it on exit.
# Procedure: ../companion-ai-specs/qa/BACKUP_RESTORE.md
#
# Usage:   MYSQL_BIN=/path/to/mysql-8.0/bin [APP_DIR=/path/to/backend] ./restore-verify.sh <file.sql.gz.enc>
#
# Prints table names and row counts only, never row contents.
set -euo pipefail
umask 077

: "${MYSQL_BIN:?set MYSQL_BIN to the bin directory of the same MySQL major.minor as production}"
PASSPHRASE_CMD="${PASSPHRASE_CMD:-security find-generic-password -s companion-ai-backup -w}"
OPENSSL=/usr/bin/openssl

die() { echo "restore check FAILED: $*" >&2; exit 1; }

[ $# -eq 1 ] && [ -f "$1" ] || die "give one backup file"
file=$1
[ -f "$file.sha256" ] || die "checksum file is missing"
(cd "$(dirname "$file")" && shasum -a 256 -c "$(basename "$file").sha256" >/dev/null) || die "checksum mismatch"
passphrase=$(bash -c "$PASSPHRASE_CMD") || die "could not read the passphrase"

work=$(mktemp -d /tmp/fcrestore.XXXXXX)   # short path: unix socket paths are length limited
sock="$work/s.sock"
cleanup() {
  "$MYSQL_BIN/mysqladmin" --no-defaults -uroot -S "$sock" shutdown >/dev/null 2>&1 || true
  rm -rf "$work"
}
trap cleanup EXIT

"$MYSQL_BIN/mysqld" --no-defaults --initialize-insecure --datadir="$work/data" >"$work/init.log" 2>&1 || die "could not initialise a server"
"$MYSQL_BIN/mysqld" --no-defaults --datadir="$work/data" --socket="$sock" --skip-networking --mysqlx=OFF \
  --pid-file="$work/pid" >"$work/server.log" 2>&1 &
for _ in $(seq 1 60); do
  "$MYSQL_BIN/mysqladmin" --no-defaults -uroot -S "$sock" ping >/dev/null 2>&1 && break
  sleep 0.5
done

sql() { "$MYSQL_BIN/mysql" --no-defaults -uroot -S "$sock" --batch --skip-column-names "$@"; }
sql -e "CREATE DATABASE restore_check CHARACTER SET utf8mb4" || die "server did not start"

"$OPENSSL" enc -d -aes-256-cbc -pbkdf2 -iter 600000 -pass fd:3 -in "$file" 3< <(printf '%s\n' "$passphrase") \
  | gunzip -c | sql restore_check || die "decrypt or import failed"

echo "server version: $(sql -e 'SELECT VERSION()')"
tables=$(sql restore_check -e "SHOW TABLES")
[ -n "$tables" ] || die "no tables restored"
for t in users migrations conversations messages workout_plans workout_sessions activity_logs; do
  grep -qx "$t" <<<"$tables" || die "table $t is missing"
done

echo "row counts:"
for t in $tables; do printf '  %-32s %s\n' "$t" "$(sql restore_check -e "SELECT COUNT(*) FROM \`$t\`")"; done

"$MYSQL_BIN/mysqlcheck" --no-defaults -uroot -S "$sock" restore_check >"$work/check.log" 2>&1 || die "mysqlcheck reported a problem"

# The import runs with foreign key checks off, so look for orphaned ownership rows explicitly.
orphans=$(sql restore_check -e "
  SELECT (SELECT COUNT(*) FROM messages m LEFT JOIN conversations c ON c.id=m.conversation_id WHERE c.id IS NULL)
       + (SELECT COUNT(*) FROM conversations c LEFT JOIN users u ON u.id=c.user_id WHERE u.id IS NULL)
       + (SELECT COUNT(*) FROM workout_plans p LEFT JOIN users u ON u.id=p.user_id WHERE u.id IS NULL)
       + (SELECT COUNT(*) FROM workout_sessions s LEFT JOIN users u ON u.id=s.user_id WHERE u.id IS NULL)
       + (SELECT COUNT(*) FROM activity_logs a LEFT JOIN users u ON u.id=a.user_id WHERE u.id IS NULL)")
[ "$orphans" = "0" ] || die "$orphans orphaned rows"
echo "orphaned rows: 0"

# Application compatibility: the given code version must be able to read the restored schema.
if [ -n "${APP_DIR:-}" ]; then
  (
    cd "$APP_DIR"
    export DB_CONNECTION=mysql DB_HOST=localhost DB_SOCKET="$sock" DB_DATABASE=restore_check DB_USERNAME=root DB_PASSWORD= AI_API_KEY=
    php artisan migrate:status --no-interaction | tail -n 8
    php artisan migrate --pretend --force --no-interaction | tail -n 8
  ) || die "the application could not read the restored database"
fi

echo "restore check OK"
