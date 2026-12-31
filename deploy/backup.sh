#!/bin/bash
# backup.sh once | loop | restore FILE
set -euo pipefail
once() {
  local n; n=$(date +%Y-%m-%d-%H%M)
  pg_dump --format=custom --file="/backups/.db-$n.part"
  pg_restore --list "/backups/.db-$n.part" >/dev/null   # an unreadable file is not a backup
  mv "/backups/.db-$n.part" "/backups/db-$n.dump"
  tar -czf "/backups/.files-$n.part" -C /files . && mv "/backups/.files-$n.part" "/backups/files-$n.tar.gz"
  find /backups -maxdepth 1 \( -name 'db-*.dump' -o -name 'files-*.tar.gz' \) -mtime "+${BACKUP_DAYS:-14}" -delete
  echo "Backup $n: $(du -h "/backups/db-$n.dump" | cut -f1)"
}
case "${1:-once}" in
  once) once ;;
  loop) while true; do sleep $(( ( $(date -d '02:15' +%s) - $(date +%s) + 86400 ) % 86400 + 1 )); once || echo "BACKUP FAILED"; done ;;
  restore)
    f="/backups/$(basename "${2:?Give the name of the dump file}")"; [ -f "$f" ] || { echo "$f is not there"; exit 1; }
    # The old database is kept under a new name. Nothing is deleted.
    old="auxoraship_before_$(date +%Y%m%d%H%M%S)"
    psql -d postgres -v ON_ERROR_STOP=1 -c "select pg_terminate_backend(pid) from pg_stat_activity where datname='auxoraship'" >/dev/null
    psql -d postgres -v ON_ERROR_STOP=1 -c "alter database auxoraship rename to $old" -c "create database auxoraship owner auxoraship_owner"
    pg_restore --exit-on-error -d auxoraship "$f"
    psql -d postgres -c "alter database auxoraship set jit = off"
    echo "Restored $f. The database from before is now called $old." ;;
esac
