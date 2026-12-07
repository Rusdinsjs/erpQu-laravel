#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "${ROOT_DIR}"

set -a
# shellcheck disable=SC1091
source "${ROOT_DIR}/.env"
set +a

docker compose -f deploy/docker-compose.dev.yml --env-file .env up -d

killall engine-daemon pos-sync-gateway 2>/dev/null || true
pkill -f "vite --port 5175" 2>/dev/null || true
pkill -f "vite --port 5176" 2>/dev/null || true

"${ROOT_DIR}/engines-rs/target/debug/engine-daemon" &
PID_ENGINE=$!

"${ROOT_DIR}/engines-rs/target/debug/pos-sync-gateway" &
PID_POS_GW=$!

(cd "${ROOT_DIR}/apps/web-admin" && npx vite --host 0.0.0.0 --port 5175) &
PID_WEB=$!

(cd "${ROOT_DIR}/apps/pos-terminal" && npx vite --host 0.0.0.0 --port 5176) &
PID_POS_UI=$!

trap 'kill ${PID_ENGINE} ${PID_POS_GW} ${PID_WEB} ${PID_POS_UI} 2>/dev/null || true' EXIT INT TERM

echo "All ErpQu Daemons Running (Engine=${PID_ENGINE}, PosGW=${PID_POS_GW}, WebAdmin=${PID_WEB}, PosUI=${PID_POS_UI})"
wait
