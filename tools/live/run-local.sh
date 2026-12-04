#!/usr/bin/env bash
#
# Checks the Loki and Elasticsearch destinations against real servers in
# Docker. Starts both, waits until they answer, runs check-local.php, and
# removes the containers afterwards (keep them with --keep). Both are
# reachable from this machine only, since Elasticsearch runs without security.
#
# Usage, from the repository root:
#   tools/live/run-local.sh [--keep]

set -euo pipefail

LOKI_IMAGE="${LOKI_IMAGE:-grafana/loki:latest}"
ELASTIC_IMAGE="${ELASTIC_IMAGE:-elastic/elasticsearch:9.3.2}"
LOKI_NAME="logward-live-loki"
ELASTIC_NAME="logward-live-elasticsearch"
KEEP=false

[[ "${1:-}" == "--keep" ]] && KEEP=true

cleanup() {
    if [[ "$KEEP" == false ]]; then
        docker rm -f "$LOKI_NAME" "$ELASTIC_NAME" >/dev/null 2>&1 || true
    else
        echo "Containers kept: $LOKI_NAME, $ELASTIC_NAME"
    fi
}
trap cleanup EXIT

command -v docker >/dev/null || { echo "Docker is needed: https://docs.docker.com/get-docker/"; exit 1; }
[[ -f vendor/autoload.php ]] || { echo "Run this from the repository root, after composer install."; exit 1; }

docker rm -f "$LOKI_NAME" "$ELASTIC_NAME" >/dev/null 2>&1 || true

echo "Starting Loki ($LOKI_IMAGE) and Elasticsearch ($ELASTIC_IMAGE)..."
docker run -d --name "$LOKI_NAME" -p 127.0.0.1:3100:3100 "$LOKI_IMAGE" >/dev/null
docker run -d --name "$ELASTIC_NAME" -p 127.0.0.1:9200:9200 \
    -e discovery.type=single-node \
    -e xpack.security.enabled=false \
    -e ES_JAVA_OPTS="-Xms512m -Xmx512m" \
    "$ELASTIC_IMAGE" >/dev/null

wait_for() {
    local name="$1" url="$2" expect="$3"
    printf "Waiting for %s" "$name"

    for _ in $(seq 1 90); do
        if curl -fsS "$url" 2>/dev/null | grep -q "$expect"; then
            echo " ready."
            return 0
        fi

        printf "."
        sleep 2
    done

    echo " not ready after 3 minutes."
    docker logs --tail 30 "$4" || true
    exit 1
}

wait_for "Loki" "http://localhost:3100/ready" "ready" "$LOKI_NAME"
wait_for "Elasticsearch" "http://localhost:9200/_cluster/health" '"status"' "$ELASTIC_NAME"

php tools/live/check-local.php
