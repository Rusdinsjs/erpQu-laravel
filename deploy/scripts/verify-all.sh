#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "${ROOT_DIR}"

sed -i 's/\r$//' start-dev.sh deploy/scripts/*.sh

echo "==> [1/4] Typechecking & Building Web Admin UI..."
(cd apps/web-admin && npm install --no-audit --no-fund && npm run build)

echo "==> [2/4] Typechecking & Building Offline-First POS Cashier UI..."
(cd apps/pos-terminal && npm install --no-audit --no-fund && npm run build)

echo "==> [3/4] Running Full Stack Startup & Demo Tenant Seeder..."
chmod +x start-dev.sh
./start-dev.sh

echo "==> [4/4] Running Full Rust + Laravel 12 Dual-Engine Quality Gate..."
(cd engines-rs && cargo clippy --workspace --all-targets -- -D warnings && cargo test --workspace)
./deploy/scripts/test-dual-engine.sh

echo "==> ALL MILESTONES (1, 2, 3, & 4) VERIFIED 100% GREEN!"
