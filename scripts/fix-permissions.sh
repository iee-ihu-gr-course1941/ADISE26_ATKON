#!/usr/bin/env bash
set -eu

ROOT="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"

if [ ! -f "$ROOT/.htaccess" ] || [ ! -d "$ROOT/public" ] || [ ! -d "$ROOT/lib" ]; then
    printf 'Error: expected repository layout was not found at %s\n' "$ROOT" >&2
    exit 1
fi

chmod 755 "$ROOT"
chmod 644 "$ROOT/.htaccess"

find "$ROOT/public" "$ROOT/lib" -type d -exec chmod 755 {} +
find "$ROOT/public" "$ROOT/lib" -type f ! -name '.env' -exec chmod 644 {} +
find "$ROOT/public" "$ROOT/lib" -type f -name '.env' -exec chmod 600 {} +

if [ -d "$ROOT/private" ]; then
    find "$ROOT/private" -type d -exec chmod 711 {} +
    find "$ROOT/private" -type f ! -name '.env' -exec chmod 644 {} +
    find "$ROOT/private" -type f -name '.env' -exec chmod 600 {} +
fi

if [ -f "$ROOT/.env" ]; then
    chmod 600 "$ROOT/.env"
fi

printf 'Permissions updated for %s\n' "$ROOT"
