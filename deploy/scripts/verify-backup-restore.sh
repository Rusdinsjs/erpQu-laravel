#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
source "${ROOT_DIR}/deploy/scripts/lib-psql.sh"

DB_NAME="${DB_NAME:-erpqu_db}"
DB_MIGRATE_USER="${DB_MIGRATE_USER:-erpqu_migrator}"
DB_MIGRATE_PASSWORD="${DB_MIGRATE_PASSWORD:-change_me_migrator_dev_only}"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-5437}"
CONTAINER="${ERPQU_PG_CONTAINER:-erpqu-postgres}"

TMP_DIR="$(mktemp -d)"
VERIFY_DB="erpqu_restore_verify_$(date +%s)"

cleanup() {
  rm -rf "${TMP_DIR}"
  run_psql "postgres://${DB_MIGRATE_USER}:${DB_MIGRATE_PASSWORD}@${DB_HOST}:${DB_PORT}/postgres" \
    -c "DROP DATABASE IF EXISTS ${VERIFY_DB} WITH (FORCE);" >/dev/null 2>&1 || true
}
trap cleanup EXIT

echo "==> [1/4] Taking backup snapshot..."
DUMP_FILE="$("${ROOT_DIR}/deploy/scripts/backup-db.sh" "${TMP_DIR}" | tail -n 1)"
sha256sum -c "${DUMP_FILE}.sha256"

echo "==> [2/4] Creating scratch verification database ${VERIFY_DB}..."
ADMIN_URL="postgres://${DB_MIGRATE_USER}:${DB_MIGRATE_PASSWORD}@${DB_HOST}:${DB_PORT}/postgres"
VERIFY_URL="postgres://${DB_MIGRATE_USER}:${DB_MIGRATE_PASSWORD}@${DB_HOST}:${DB_PORT}/${VERIFY_DB}"
run_psql "${ADMIN_URL}" -v ON_ERROR_STOP=1 -c "CREATE DATABASE ${VERIFY_DB};"

echo "==> [3/4] Restoring backup into ${VERIFY_DB}..."
if command -v pg_restore >/dev/null 2>&1; then
  PGPASSWORD="${DB_MIGRATE_PASSWORD}" pg_restore \
    -h "${DB_HOST}" -p "${DB_PORT}" -U "${DB_MIGRATE_USER}" -d "${VERIFY_DB}" \
    --no-owner --exit-on-error "${DUMP_FILE}"
else
  docker exec -i -e "PGPASSWORD=${DB_MIGRATE_PASSWORD}" "${CONTAINER}" \
    pg_restore -U "${DB_MIGRATE_USER}" -d "${VERIFY_DB}" --no-owner --exit-on-error < "${DUMP_FILE}"
fi

echo "==> [4/4] Running FULL Fail-Closed RLS & Append-Only Immutability audit on restored DB..."
TABLE_COUNT="$(run_psql "${VERIFY_URL}" -tAc "SELECT COUNT(*) FROM pg_tables WHERE schemaname IN ('kernel','master','inventory','sales','pos','procurement','invoicing','accounting');")"
if [[ "${TABLE_COUNT}" -lt 25 ]]; then
  echo "ERROR: Restored DB only has ${TABLE_COUNT} tables!" >&2
  exit 1
fi
run_psql "${VERIFY_URL}" -v ON_ERROR_STOP=1 < "${ROOT_DIR}/database/tests/assert_rls_coverage.sql"
echo "==> Backup & Restore drill PASSED (${TABLE_COUNT} modular tables + 5/5 RLS/Immutability gates verified)!"
