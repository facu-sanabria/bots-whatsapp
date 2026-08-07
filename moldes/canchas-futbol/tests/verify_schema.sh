#!/usr/bin/env bash
# Crea una DB scratch, importa el esquema genérico y verifica las tablas.
set -euo pipefail
DB="bot_test_$$"
MYSQL_BIN="${MYSQL_BIN:-mysql}"
MYSQL() { "$MYSQL_BIN" -h "${MYSQL_HOST:-127.0.0.1}" -P "${MYSQL_PORT:-3306}" -u "${MYSQL_USER:-root}" ${MYSQL_PASSWORD:+-p"$MYSQL_PASSWORD"} "$@"; }
HERE="$(cd "$(dirname "$0")/.." && pwd)"

MYSQL -e "CREATE DATABASE \`$DB\`;"
trap 'MYSQL -e "DROP DATABASE IF EXISTS \`'"$DB"'\`;" >/dev/null 2>&1 || true' EXIT

MYSQL "$DB" < "$HERE/setup.template.sql"

for t in recursos reservas bloqueos bloqueos_rango configuracion_recurso bot_sesiones bot_mensajes admin_intentos; do
  if MYSQL -N -B -e "SELECT table_name FROM information_schema.tables WHERE table_schema='$DB' AND table_name='$t';" | grep -qx "$t"; then
    echo "ok: tabla $t"
  else
    echo "FAIL: falta tabla $t"; exit 1
  fi
done

# El índice que evita el sobreturno: sin él, dos personas reservan el mismo slot.
if MYSQL -N -B -e "SELECT index_name FROM information_schema.statistics
                   WHERE table_schema='$DB' AND table_name='reservas'
                     AND index_name='reservas_slot_activo_uq' LIMIT 1;" | grep -q .; then
  echo "ok: índice reservas_slot_activo_uq"
else
  echo "FAIL: falta el índice reservas_slot_activo_uq"; exit 1
fi

echo "OK schema"
