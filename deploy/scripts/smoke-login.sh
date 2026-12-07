#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "${ROOT_DIR}"

set -a
# shellcheck disable=SC1091
source "${ROOT_DIR}/.env"
set +a

pgrep -x engine-daemon >/dev/null || (nohup "${ROOT_DIR}/engines-rs/target/debug/engine-daemon" >/tmp/erpqu-engine-daemon.log 2>&1 </dev/null &)
pgrep -f pos-sync-gateway >/dev/null || (nohup "${ROOT_DIR}/engines-rs/target/debug/pos-sync-gateway" >/tmp/erpqu-pos-gateway.log 2>&1 </dev/null &)
sleep 1

echo -n "Engine RPC  : " && curl -fsS http://127.0.0.1:50052/health && echo ""
echo -n "POS Gateway : " && curl -fsS http://127.0.0.1:8185/health && echo ""
echo -n "Login Check : "
curl -fsS -X POST http://127.0.0.1:8085/api/v1/auth/login \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json' \
  --data-raw '{"tenant_id":"0193a200-0000-7000-8000-000000000100","email":"admin@erpqu.id","password":"password"}' | cut -c1-240
echo ""
