#!/usr/bin/env bash
# Crea DB scratch, importa el esquema, corre el smoke test PHP, limpia.
set -euo pipefail
DB="reservas_test_$$"
MYSQL_BIN="${MYSQL_BIN:-mysql}"
MYSQL() { "$MYSQL_BIN" -h "${MYSQL_HOST:-127.0.0.1}" -P "${MYSQL_PORT:-3306}" -u "${MYSQL_USER:-root}" ${MYSQL_PASSWORD:+-p"$MYSQL_PASSWORD"} "$@"; }
HERE="$(cd "$(dirname "$0")/.." && pwd)"

MYSQL -e "CREATE DATABASE \`$DB\`;"
trap 'MYSQL -e "DROP DATABASE IF EXISTS \`'"$DB"'\`;" >/dev/null 2>&1 || true' EXIT
MYSQL "$DB" < "$HERE/setup.template.sql"

# -c php-local.ini habilita pdo_mysql en el php CLI (igual que el server local).
TDB_HOST="${MYSQL_HOST:-127.0.0.1}" TDB_PORT="${MYSQL_PORT:-3306}" TDB_NAME="$DB" \
  TDB_USER="${MYSQL_USER:-root}" TDB_PASS="${MYSQL_PASSWORD:-}" \
  php -c "$HERE/php-local.ini" "$(cygpath -w "$HERE/tests/verify_reservas.php" 2>/dev/null || echo "$HERE/tests/verify_reservas.php")"
