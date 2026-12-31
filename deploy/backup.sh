#!/bin/bash
# backup.sh once | loop | restore FILE | files FILE (writes the unlocked archive to the output)
set -euo pipefail
umask 077
lock() { openssl enc -aes-256-cbc -pbkdf2 -iter 200000 -salt -pass env:BACKUP_KEY; }
unlock() { openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -pass env:BACKUP_KEY; }
# Reads to the end, so a file that was cut off is found too.
check() { pg_restore --list >/dev/null && cat >/dev/null; }
once() {
  : "${BACKUP_KEY:?BACKUP_KEY is missing in .env.db}"
  local n; n=$(date +%Y-%m-%d-%H%M)
  pg_dump --format=custom | lock > "/backups/.db-$n.part"
  unlock < "/backups/.db-$n.part" | check   # an unreadable file is not a backup
  mv "/backups/.db-$n.part" "/backups/db-$n.dump.enc"
  tar -cz -C /files . | lock > "/backups/.files-$n.part" && mv "/backups/.files-$n.part" "/backups/files-$n.tar.gz.enc"
  find /backups -maxdepth 1 -name ".*.part" -mmin +600 -delete   # left by a run that was cut off
  find /backups -maxdepth 1 \( -name 'db-*.dump.enc' -o -name 'files-*.tar.gz.enc' \) -mtime "+${BACKUP_DAYS:-14}" -delete
  [ -d /state ] && touch /state/backup   # the server check reads this
  echo "Backup $n: $(du -h "/backups/db-$n.dump.enc" | cut -f1)"
}
case "${1:-once}" in
  once) once ;;
  loop) while true; do sleep $(( ( $(date -d '02:15' +%s) - $(date +%s) + 86400 ) % 86400 + 1 )); bash "$0" once || echo "BACKUP FAILED"; done ;;
  files) unlock < "/backups/$(basename "$2")" ;;
  restore)
    unlock < "/backups/$(basename "${2:-}")" | check || { echo "This file cannot be read with BACKUP_KEY. Nothing was changed."; exit 1; }
    f="/backups/$(basename "${2:?Give the name of the dump file}")"; [ -f "$f" ] || { echo "$f is not there"; exit 1; }
    # The old database is kept under a new name. Nothing is deleted.
    old="auxoraship_before_$(date +%Y%m%d%H%M%S)"
    psql -d postgres -v ON_ERROR_STOP=1 -c "select pg_terminate_backend(pid) from pg_stat_activity where datname='auxoraship'" >/dev/null
    psql -d postgres -v ON_ERROR_STOP=1 -c "alter database auxoraship rename to $old" -c "create database auxoraship owner auxoraship_owner"
    unlock < "$f" | pg_restore --exit-on-error -d auxoraship
    psql -d postgres -c "alter database auxoraship set jit = off"
    echo "Restored $f. The database from before is now called $old." ;;
esac
