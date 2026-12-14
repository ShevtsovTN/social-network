#!/usr/bin/env bash
# Поведение Tarantool при исчерпании memtx_memory (ДЗ «Применение In-Memory СУБД»): одноразовый экземпляр с малой памятью
# (32 МБ, тот же образ и конфиг, свой том), рабочий Tarantool не затрагивается. Итог — docs/homework-inmemory/results/tarantool-memory.txt.
set -euo pipefail
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
root="$(cd "${here}/../.." && pwd)"
name="social-network-tarantool-small"
compose() { (cd "$root" && docker compose -f docker-compose.yaml "$@"); }
user="$(compose exec -T tarantool printenv TARANTOOL_USER | tr -d '\r')"
password="$(compose exec -T tarantool printenv TARANTOOL_PASSWORD | tr -d '\r')"
admin_password="$(compose exec -T tarantool printenv TARANTOOL_ADMIN_PASSWORD | tr -d '\r')"
trap 'docker rm -f -v "$name" >/dev/null 2>&1 || true' EXIT
docker rm -f -v "$name" >/dev/null 2>&1 || true
docker run -d --name "$name" --memory 256m --cpus 1 \
    -v "${root}/social-network-docker/tarantool:/opt/tarantool/default:ro" \
    -e TT_MEMTX_MEMORY=33554432 -e TARANTOOL_USER="$user" -e TARANTOOL_PASSWORD="$password" -e TARANTOOL_ADMIN_PASSWORD="$admin_password" \
    tarantool/tarantool:3.9.0 >/dev/null
for _ in $(seq 1 30); do
    docker exec "$name" sh -c "echo 'return box.info.status' | console" 2>/dev/null | grep -q running && break
    sleep 1
done
docker exec "$name" sh -c 'unset TT_INSTANCE_NAME TT_APP_NAME TT_CONFIG TT_WAL_MODE TT_MEMTX_MEMORY; exec tarantool /opt/tarantool/default/memory-limit.lua' \
    | tee "${root}/docs/homework-inmemory/results/tarantool-memory.txt"
