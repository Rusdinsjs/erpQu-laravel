#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "${ROOT_DIR}"

if [[ -f "${ROOT_DIR}/.env" ]]; then
  set -a
  # shellcheck disable=SC1091
  source "${ROOT_DIR}/.env"
  set +a
fi

echo "==> Ensuring Rust engine-daemon is running on ${ENGINE_HTTP_RPC_ADDR:-0.0.0.0:50052}..."
killall engine-daemon 2>/dev/null || true
nohup "${ROOT_DIR}/engines-rs/target/debug/engine-daemon" >/tmp/erpqu-engine-daemon.log 2>&1 </dev/null &

for _ in {1..15}; do
  if curl -fsS http://127.0.0.1:50052/health >/dev/null 2>&1; then
    break
  fi
  sleep 0.5
done
curl -fsS http://127.0.0.1:50052/health
echo ""

echo "==> Ensuring Rust pos-sync-gateway is running on 0.0.0.0:${POS_GATEWAY_PORT:-8185}..."
killall pos-sync-gateway 2>/dev/null || true
nohup "${ROOT_DIR}/engines-rs/target/debug/pos-sync-gateway" >/tmp/erpqu-pos-sync-gateway.log 2>&1 </dev/null &

for _ in {1..15}; do
  if curl -fsS "http://127.0.0.1:${POS_GATEWAY_PORT:-8185}/health" >/dev/null 2>&1; then
    break
  fi
  sleep 0.5
done
curl -fsS "http://127.0.0.1:${POS_GATEWAY_PORT:-8185}/health"
echo ""

echo "==> Running Laravel 12 Unit + Live Dual-Engine Feature Tests (FrankenPHP <-> PostgreSQL 17 RLS <-> Rust)..."
docker exec \
  -e DB_CONNECTION=pgsql \
  -e DB_HOST=postgres \
  -e DB_PORT=5432 \
  -e DB_DATABASE="${DB_NAME:-erpqu_db}" \
  -e DB_USERNAME="${DB_APP_USER:-erpqu_app}" \
  -e DB_PASSWORD="${DB_APP_PASSWORD:-change_me_app_dev_only}" \
  -e DB_MIGRATE_USER="${DB_MIGRATE_USER:-erpqu_migrator}" \
  -e DB_MIGRATE_PASSWORD="${DB_MIGRATE_PASSWORD:-change_me_migrator_dev_only}" \
  -e ENGINE_HTTP_RPC_URL="http://host.docker.internal:50052" \
  -e POS_GATEWAY_URL="http://host.docker.internal:${POS_GATEWAY_PORT:-8185}" \
  -e INTERNAL_RPC_SHARED_SECRET="${INTERNAL_RPC_SHARED_SECRET}" \
  erpqu-laravel php artisan test
