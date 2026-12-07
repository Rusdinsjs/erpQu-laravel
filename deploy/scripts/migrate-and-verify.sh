#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"

if [[ -f "${ROOT_DIR}/.env" ]]; then
  set -a
  # shellcheck disable=SC1091
  source "${ROOT_DIR}/.env"
  set +a
fi

MIGRATE_URL="${MIGRATION_DATABASE_URL:?MIGRATION_DATABASE_URL must be set}"

echo "==> Running ErpQu Wave-1 SQL Migrations..."
for sql_file in "${ROOT_DIR}"/database/migrations/*.sql; do
  echo "  -> Applying $(basename "${sql_file}")"
  psql "${MIGRATE_URL}" -v ON_ERROR_STOP=1 -f "${sql_file}"
done

echo "==> Running Fail-Closed Multi-Tenant RLS & Schema Grant Audit..."
psql "${MIGRATE_URL}" -v ON_ERROR_STOP=1 -f "${ROOT_DIR}/database/tests/assert_rls_coverage.sql"

echo "==> All migrations and RLS security assertions succeeded!"
