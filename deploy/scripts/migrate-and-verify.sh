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

echo "==> Ensuring Migration Ledger (public.erpqu_schema_migrations)..."
psql "${MIGRATE_URL}" -v ON_ERROR_STOP=1 <<'EOSQL' >/dev/null
CREATE TABLE IF NOT EXISTS public.erpqu_schema_migrations (
    filename   VARCHAR(180) PRIMARY KEY,
    applied_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
EOSQL

# Backfill ledger if database was initialized before tracking table existed
HAS_TENANTS="$(psql "${MIGRATE_URL}" -tAc "SELECT to_regclass('kernel.tenants') IS NOT NULL;")"

echo "==> Running ErpQu Wave-1 SQL Migrations (Idempotent)..."
for sql_file in "${ROOT_DIR}"/database/migrations/*.sql; do
  fname="$(basename "${sql_file}")"
  already="$(psql "${MIGRATE_URL}" -tAc "SELECT 1 FROM public.erpqu_schema_migrations WHERE filename = '${fname}';")"
  if [[ "${already}" == "1" ]]; then
    echo "  -> [SKIP] ${fname} (already applied)"
    continue
  fi

  if [[ "${HAS_TENANTS}" == "t" ]]; then
    echo "  -> [RECORD] ${fname} (existing schema detected)"
    psql "${MIGRATE_URL}" -v ON_ERROR_STOP=1 -c "INSERT INTO public.erpqu_schema_migrations (filename) VALUES ('${fname}') ON CONFLICT DO NOTHING;" >/dev/null
    continue
  fi

  echo "  -> [APPLY] ${fname}"
  psql "${MIGRATE_URL}" -v ON_ERROR_STOP=1 -f "${sql_file}"
  psql "${MIGRATE_URL}" -v ON_ERROR_STOP=1 -c "INSERT INTO public.erpqu_schema_migrations (filename) VALUES ('${fname}');" >/dev/null
done

echo "==> Running Fail-Closed Multi-Tenant RLS & Schema Grant Audit..."
psql "${MIGRATE_URL}" -v ON_ERROR_STOP=1 -f "${ROOT_DIR}/database/tests/assert_rls_coverage.sql"

echo "==> All migrations and RLS security assertions succeeded!"
