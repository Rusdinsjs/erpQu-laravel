#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
source "${ROOT_DIR}/deploy/scripts/lib-psql.sh"

MONTHS_AHEAD="${1:-18}"
DB_NAME="${DB_NAME:-erpqu_db}"
DB_MIGRATE_USER="${DB_MIGRATE_USER:-erpqu_migrator}"
DB_MIGRATE_PASSWORD="${DB_MIGRATE_PASSWORD:-change_me_migrator_dev_only}"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-5437}"

MIGRATE_URL="postgres://${DB_MIGRATE_USER}:${DB_MIGRATE_PASSWORD}@${DB_HOST}:${DB_PORT}/${DB_NAME}"

echo "==> Provisioning upcoming ${MONTHS_AHEAD} months of append-only ledger partitions..."
RESULT="$(run_psql "${MIGRATE_URL}" -tAc "SELECT kernel.provision_upcoming_ledger_partitions(${MONTHS_AHEAD});")"
echo "    Result: ${RESULT}"

echo "==> Re-verifying Fail-Closed RLS & Append-Only Immutability across all partitions..."
run_psql "${MIGRATE_URL}" -v ON_ERROR_STOP=1 < "${ROOT_DIR}/database/tests/assert_rls_coverage.sql"
echo "==> Partition rollover & security audit completed cleanly!"
