#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"

if [[ -f "${ROOT_DIR}/.env" ]]; then
  set -a
  # shellcheck disable=SC1091
  source "${ROOT_DIR}/.env"
  set +a
fi

# shellcheck disable=SC1091
source "${ROOT_DIR}/deploy/scripts/lib-psql.sh"

MIGRATE_URL="${MIGRATION_DATABASE_URL:-postgres://${DB_MIGRATE_USER:-erpqu_migrator}:${DB_MIGRATE_PASSWORD:-change_me_migrator_dev_only}@${DB_HOST:-127.0.0.1}:${DB_PORT:-5437}/${DB_NAME:-erpqu_db}}"

echo "==> Ensuring Migration Ledger (public.erpqu_schema_migrations)..."
run_psql "${MIGRATE_URL}" -v ON_ERROR_STOP=1 <<'EOSQL' >/dev/null
CREATE TABLE IF NOT EXISTS public.erpqu_schema_migrations (
    filename   VARCHAR(180) PRIMARY KEY,
    applied_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
EOSQL

# Backfill ledger ONLY if database was initialized before tracking table had any records (Wave 1: 0001..0800)
HAS_TENANTS="$(run_psql "${MIGRATE_URL}" -tAc "SELECT to_regclass('kernel.tenants') IS NOT NULL;")"
RECORDED_COUNT="$(run_psql "${MIGRATE_URL}" -tAc "SELECT COUNT(*) FROM public.erpqu_schema_migrations;")"
NEEDS_LEGACY_BACKFILL="false"
if [[ "${HAS_TENANTS}" == "t" && "${RECORDED_COUNT}" == "0" ]]; then
  NEEDS_LEGACY_BACKFILL="true"
fi

echo "==> Running ErpQu SQL Migrations (Idempotent)..."
for sql_file in "${ROOT_DIR}"/database/migrations/*.sql; do
  fname="$(basename "${sql_file}")"
  if [[ ! "${fname}" =~ ^[0-9]{4}_[a-zA-Z0-9_]+\.sql$ ]]; then
    echo "ERROR: Invalid migration filename '${fname}' (expected NNNN_snake_case.sql)." >&2
    exit 1
  fi

  already="$(run_psql "${MIGRATE_URL}" -tAc "SELECT 1 FROM public.erpqu_schema_migrations WHERE filename = '${fname}';")"
  if [[ "${already}" == "1" ]]; then
    echo "  -> [SKIP] ${fname} (already applied)"
    continue
  fi

  mig_num="${fname%%_*}"
  if [[ "${NEEDS_LEGACY_BACKFILL}" == "true" && $((10#${mig_num})) -le 800 ]]; then
    echo "  -> [RECORD] ${fname} (legacy Wave-1 schema detected before tracking table)"
    run_psql "${MIGRATE_URL}" -v ON_ERROR_STOP=1 -c "INSERT INTO public.erpqu_schema_migrations (filename) VALUES ('${fname}') ON CONFLICT DO NOTHING;" >/dev/null
    continue
  fi

  echo "  -> [APPLY] ${fname}"
  {
    printf 'BEGIN;\n'
    cat "${sql_file}"
    printf "\nINSERT INTO public.erpqu_schema_migrations (filename) VALUES ('%s');\nCOMMIT;\n" "${fname}"
  } | run_psql "${MIGRATE_URL}" -v ON_ERROR_STOP=1 >/dev/null
done

echo "==> Syncing Idempotent Seed Helper Functions (database/seeds/*.sql)..."
for seed_file in "${ROOT_DIR}"/database/seeds/*.sql; do
  [[ -f "${seed_file}" ]] || continue
  echo "  -> [SYNC] $(basename "${seed_file}")"
  run_psql "${MIGRATE_URL}" -v ON_ERROR_STOP=1 < "${seed_file}" >/dev/null
done

echo "==> Running Fail-Closed Multi-Tenant RLS & Schema Grant Audit..."
run_psql "${MIGRATE_URL}" -v ON_ERROR_STOP=1 < "${ROOT_DIR}/database/tests/assert_rls_coverage.sql"

echo "==> All migrations and RLS security assertions succeeded!"
