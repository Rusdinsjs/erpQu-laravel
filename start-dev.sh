#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "${ROOT_DIR}"

cp -n .env.example .env 2>/dev/null || true
set -a
# shellcheck disable=SC1091
source .env
set +a

echo "==> [1/5] Starting PostgreSQL 17, Redis 7, NATS JetStream, & FrankenPHP Laravel 12..."
docker compose -f deploy/docker-compose.dev.yml --env-file .env up -d

echo "==> [2/5] Applying Wave-1 SQL Migrations, RLS Security Gate, & Trading Presets..."
# shellcheck disable=SC1091
source "${ROOT_DIR}/deploy/scripts/lib-psql.sh"
./deploy/scripts/migrate-and-verify.sh
run_psql "${MIGRATION_DATABASE_URL}" -v ON_ERROR_STOP=1 < database/seeds/001_indonesia_retail_dist_preset.sql >/dev/null

echo "==> [3/5] Starting Rust Core Engine Daemon (:50051 gRPC / :50052 HTTP-RPC) & POS Sync Gateway (:8185)..."
(cd engines-rs && cargo build --bins)
killall engine-daemon pos-sync-gateway 2>/dev/null || true
nohup ./engines-rs/target/debug/engine-daemon >/tmp/erpqu-engine-daemon.log 2>&1 </dev/null &
nohup ./engines-rs/target/debug/pos-sync-gateway >/tmp/erpqu-pos-gateway.log 2>&1 </dev/null &
sleep 1

echo "==> [4/5] Seeding Demo Tenant (PT Nusantara Distribusi & Retail)..."
docker exec \
  -e DB_MIGRATE_USER="${DB_MIGRATE_USER}" \
  -e DB_MIGRATE_PASSWORD="${DB_MIGRATE_PASSWORD}" \
  erpqu-laravel php artisan erpqu:seed-demo

echo "==> [5/6] Starting Frontend Dev Servers (:5175 Web Admin & :5176 POS Cashier)..."
pkill -f "vite --port 5175" 2>/dev/null || true
pkill -f "vite --port 5176" 2>/dev/null || true
(cd "${ROOT_DIR}/apps/web-admin" && nohup npm run dev -- --host 0.0.0.0 >/tmp/erpqu-web-admin.log 2>&1 </dev/null &)
(cd "${ROOT_DIR}/apps/pos-terminal" && nohup npm run dev -- --host 0.0.0.0 >/tmp/erpqu-pos-terminal.log 2>&1 </dev/null &)
sleep 2

echo "==> [6/6] ErpQu Full-Stack is LIVE!"
echo "  - Web Admin UI         : http://localhost:5175"
echo "  - POS Cashier UI       : http://localhost:5176"
echo "  - Laravel 12 API       : http://localhost:8085/api/v1/kernel/catalog"
echo "  - Rust Engine RPC      : http://localhost:50052/health"
echo "  - Rust POS Sync Gateway: http://localhost:8185/health"
