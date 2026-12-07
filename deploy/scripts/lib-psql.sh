#!/usr/bin/env bash
# Shared psql runner: uses host psql when installed, otherwise falls back to docker exec on erpqu-postgres.

run_psql() {
  local db_url="$1"
  shift

  if command -v psql >/dev/null 2>&1; then
    psql "${db_url}" "$@"
    return
  fi

  local container="${DB_CONTAINER:-erpqu-postgres}"
  if ! command -v docker >/dev/null 2>&1; then
    echo "ERROR: Neither 'psql' nor 'docker' was found in PATH." >&2
    return 1
  fi

  if [[ "$(docker inspect -f '{{.State.Running}}' "${container}" 2>/dev/null || true)" != "true" ]]; then
    echo "ERROR: 'psql' is not installed on host and container '${container}' is not running." >&2
    echo "       Start it with: docker compose -f deploy/docker-compose.dev.yml --env-file .env up -d postgres" >&2
    return 1
  fi

  # Rewrite loopback host/port (e.g. 127.0.0.1:5437) so psql inside the container connects to port 5432.
  local container_url
  container_url="$(printf '%s' "${db_url}" | sed -E 's/@(127\.0\.0\.1|localhost)(:[0-9]+)?\//@127.0.0.1:5432\//')"
  docker exec -i "${container}" psql "${container_url}" "$@"
}
