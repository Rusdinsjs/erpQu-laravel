#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "${ROOT_DIR}"

sed -i 's/\r$//' start-dev.sh deploy/scripts/*.sh

echo "==> [1/6] Typechecking & Building Web Admin UI..."
(cd apps/web-admin && npm install --no-audit --no-fund && npm run build)

echo "==> [2/6] Typechecking & Building Offline-First POS Cashier UI..."
(cd apps/pos-terminal && npm install --no-audit --no-fund && npm run build)

echo "==> [3/6] Running Full Stack Startup, Migrations, RLS Audit & Demo Seeder..."
chmod +x start-dev.sh deploy/scripts/*.sh
./start-dev.sh

echo "==> [4/6] Verifying Monthly Partition Rollover & Backup/Restore RLS Drill..."
./deploy/scripts/rollover-partitions.sh 18
./deploy/scripts/verify-backup-restore.sh

echo "==> [5/6] Running Rust Clippy + Live PG17 Integration & Concurrency Suite..."
(cd engines-rs && cargo clippy --workspace --all-targets -- -D warnings && cargo test --workspace)

echo "==> [6/6] Running Laravel 12 PSR-12 Pint + Live Dual-Engine E2E + Config Cache Gate..."
docker exec erpqu-laravel ./vendor/bin/pint --preset psr12 --test \
  bootstrap/app.php config/erpqu.php routes/api.php routes/console.php \
  platform modules bridges tests/Feature tests/Unit
./deploy/scripts/test-dual-engine.sh
docker exec erpqu-laravel php artisan config:cache
./deploy/scripts/smoke-login.sh
docker exec erpqu-laravel php artisan config:clear

echo "==> ALL ERPQU ENTERPRISE GATES (P0–P3) VERIFIED 100% GREEN!"
