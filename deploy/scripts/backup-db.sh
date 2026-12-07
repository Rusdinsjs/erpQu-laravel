#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
OUT_DIR="${1:-${ROOT_DIR}/deploy/volumes/backups}"
mkdir -p "${OUT_DIR}"

DB_NAME="${DB_NAME:-erpqu_db}"
DB_MIGRATE_USER="${DB_MIGRATE_USER:-erpqu_migrator}"
DB_MIGRATE_PASSWORD="${DB_MIGRATE_PASSWORD:-change_me_migrator_dev_only}"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-5437}"
CONTAINER="${ERPQU_PG_CONTAINER:-erpqu-postgres}"

STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
DUMP_FILE="${OUT_DIR}/erpqu_${DB_NAME}_${STAMP}.dump"

echo "==> Creating compressed PostgreSQL backup -> ${DUMP_FILE}"
if command -v pg_dump >/dev/null 2>&1; then
  PGPASSWORD="${DB_MIGRATE_PASSWORD}" pg_dump \
    -h "${DB_HOST}" -p "${DB_PORT}" -U "${DB_MIGRATE_USER}" -d "${DB_NAME}" \
    -Fc --no-owner -f "${DUMP_FILE}"
else
  docker exec -e "PGPASSWORD=${DB_MIGRATE_PASSWORD}" "${CONTAINER}" \
    pg_dump -U "${DB_MIGRATE_USER}" -d "${DB_NAME}" -Fc --no-owner > "${DUMP_FILE}"
fi

sha256sum "${DUMP_FILE}" > "${DUMP_FILE}.sha256"
echo "==> Backup complete ($(du -h "${DUMP_FILE}" | awk '{print $1}')) • SHA-256 written to ${DUMP_FILE}.sha256"
echo "${DUMP_FILE}"
