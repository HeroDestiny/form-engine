#!/bin/sh
set -eu
umask 077
partial=$(mktemp "/backups/form-engine-$(date -u +%Y%m%dT%H%M%SZ)-XXXXXX")
archive="$partial.dump"
storage_partial="$partial.storage.tar.gz.partial"
storage_archive="$archive.storage.tar.gz"
trap 'rm -f "$partial" "$archive.sha256.partial" "$storage_partial" "$storage_archive.sha256.partial"' EXIT HUP INT TERM
pg_dump --format=custom --no-owner --no-privileges --file="$partial"
pg_restore --list "$partial" >/dev/null
mv "$partial" "$archive"
sha256sum "$archive" > "$archive.sha256.partial"
mv "$archive.sha256.partial" "$archive.sha256"
if [ -d /storage-private ]; then
  tar -czf "$storage_partial" -C /storage-private .
  tar -tzf "$storage_partial" >/dev/null
  mv "$storage_partial" "$storage_archive"
  sha256sum "$storage_archive" > "$storage_archive.sha256.partial"
  mv "$storage_archive.sha256.partial" "$storage_archive.sha256"
fi
printf 'Backup concluído: %s\n' "$archive"
