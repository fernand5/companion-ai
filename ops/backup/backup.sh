#!/usr/bin/env bash
# Encrypted, transactionally consistent MySQL backup, pulled over SSH to the operator's machine.
# Procedure, access rules and retention: ../companion-ai-specs/qa/BACKUP_RESTORE.md
#
# Usage:   BACKUP_DIR=/path/outside/any/repo ./backup.sh <user@ssh.region.render.com>
#
# No database credential is stored or passed on this machine: the dump runs inside the database
# service and reads that container's own MYSQL_* variables. Plain SQL is never written to a file.
# The passphrase comes from the macOS Keychain (override with PASSPHRASE_CMD).
# DUMP_COMMAND replaces the SSH step and exists only for the local drill against synthetic data.
set -euo pipefail
umask 077

: "${BACKUP_DIR:?set BACKUP_DIR to a directory outside every git repository}"
PASSPHRASE_CMD="${PASSPHRASE_CMD:-security find-generic-password -s companion-ai-backup -w}"
OPENSSL=/usr/bin/openssl

die() { echo "backup FAILED: $*" >&2; exit 1; }

mkdir -p "$BACKUP_DIR"
if git -C "$BACKUP_DIR" rev-parse --is-inside-work-tree >/dev/null 2>&1; then
  die "BACKUP_DIR is inside a git repository"
fi
passphrase=$(bash -c "$PASSPHRASE_CMD") || die "could not read the passphrase"
[ "${#passphrase}" -ge 8 ] || die "passphrase is empty or too short"

# Runs on the database service. pipefail there so a failing mysqldump is not hidden by gzip.
REMOTE_DUMP='bash -c '\''set -o pipefail; MYSQL_PWD="$MYSQL_PASSWORD" mysqldump --single-transaction --quick --routines --triggers --no-tablespaces --set-gtid-purged=OFF --hex-blob --default-character-set=utf8mb4 -u"$MYSQL_USER" "$MYSQL_DATABASE" | gzip -c'\'''

if [ -z "${DUMP_COMMAND:-}" ]; then
  [ $# -eq 1 ] || die "give the SSH target of the database service"
  target=$1
fi

name="companion-ai-$(date -u +%Y%m%dT%H%M%SZ)"
final="$BACKUP_DIR/$name.sql.gz.enc"
partial="$final.partial"
trap 'rm -f "$partial"' EXIT
[ ! -e "$final" ] || die "$final already exists"

dump() {
  if [ -n "${DUMP_COMMAND:-}" ]; then
    bash -c "set -o pipefail; $DUMP_COMMAND"
  else
    ssh -T "$target" "$REMOTE_DUMP"
  fi
}
decrypt() { "$OPENSSL" enc -d -aes-256-cbc -pbkdf2 -iter 600000 -pass fd:3 -in "$1" 3< <(printf '%s\n' "$passphrase"); }

dump | "$OPENSSL" enc -aes-256-cbc -pbkdf2 -iter 600000 -salt -pass fd:3 -out "$partial" \
  3< <(printf '%s\n' "$passphrase") || die "dump or encryption returned an error"

# Completeness: it must decrypt, be a whole gzip stream and end with mysqldump's trailer.
decrypt "$partial" | gzip -t || die "archive does not decrypt to a complete gzip stream"
trailer=$(decrypt "$partial" | gunzip -c | tail -n 1)
case "$trailer" in
  "-- Dump completed"*) ;;
  *) die "dump has no completion trailer" ;;
esac

mv "$partial" "$final"
(cd "$BACKUP_DIR" && shasum -a 256 "$name.sql.gz.enc" > "$name.sql.gz.enc.sha256")
echo "backup OK: $final ($(wc -c < "$final" | tr -d ' ') bytes)"
