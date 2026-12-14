#!/usr/bin/env bash
# Сохранность подтверждённых записей при kill -9 Tarantool под нагрузкой на запись и время восстановления (ДЗ «Применение
# In-Memory СУБД»). Для каждого режима WAL (write и fsync): Tarantool пересоздаётся в нужном режиме, клиент (durability.lua)
# шлёт сообщения через UDF от 64 файберов, через 5 с Tarantool убивается SIGKILL, затем запускается снова; скрипт мерит время
# до готовности (snapshot 2,1 млн сообщений + WAL) и сверяет: каждое подтверждённое сообщение должно найтись.
# Важно: SIGKILL убивает процесс, но не ОС. Записанное в WAL вызовом write() переживает остановку процесса и в режиме write;
# от сбоя ОС или питания защищает только fsync. Этого стенд не проверяет (см. отчёт).
# Итоги: docs/homework-inmemory/results/tarantool-durability.md. Рабочий режим WAL (write) возвращается в конце.
set -euo pipefail
export LC_ALL=C
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
root="$(cd "${here}/../.." && pwd)"
results="${root}/docs/homework-inmemory/results"
stamp="$(date +%s)"
clients="${CLIENTS:-64}"
load_seconds="${LOAD_SECONDS:-5}"
client_name="social-network-tarantool-durability-client"
network="${COMPOSE_NETWORK:-social-network_backend}"
data="$(mktemp -d)"

compose() { (cd "$root" && docker compose -f docker-compose.yaml "$@"); }
value() { echo "return $1" | compose exec -T tarantool console | sed -n 2p | sed 's/^- //' | tr -d '\r'; }
env_of() { compose exec -T tarantool printenv "$1" | tr -d '\r'; }
now() { date +%s.%N; }
cleanup() { docker rm -f "$client_name" >/dev/null 2>&1 || true; rm -rf "$data"; }
trap cleanup EXIT

user="$(env_of TARANTOOL_USER)"; password="$(env_of TARANTOOL_PASSWORD)"; admin_password="$(env_of TARANTOOL_ADMIN_PASSWORD)"
client() {
    docker run "$@" --name "$client_name" --network "$network" -v "${root}/social-network-docker/tarantool:/opt/tarantool/default:ro" -v "${data}:/data" \
        -e RUN="$run" -e CLIENTS="$clients" -e DIALOG="d0000000-0000-4000-8000-000000000001" -e TARANTOOL_HOST=tarantool -e TARANTOOL_PORT=3301 \
        -e TARANTOOL_USER="$user" -e TARANTOOL_PASSWORD="$password" -e TARANTOOL_ADMIN_PASSWORD="$admin_password" \
        --entrypoint sh tarantool/tarantool:3.9.0 -c "unset TT_INSTANCE_NAME TT_APP_NAME TT_CONFIG TT_WAL_MODE TT_MEMTX_MEMORY; exec tarantool /opt/tarantool/default/durability.lua $mode_arg"
}

{
    echo "# Остановка Tarantool SIGKILL под нагрузкой на запись"
    echo
    echo "Клиент: ${clients} файберов шлют сообщения через UDF, через ${load_seconds} с после старта нагрузки — kill -9. Перед убийством в space было около $(value "box.space.dialog_messages:count()") сообщений."
    echo
    echo "| Режим WAL | Подтверждено до убийства | Потеряно подтверждённых | Восстановление, с | Сообщений после |"
    echo "|---|---|---|---|---|"
} > "${results}/tarantool-durability.md"

for wal in write fsync; do
    run="${stamp}-${wal}"
    TARANTOOL_WAL_MODE="$wal" compose up -d --no-deps --force-recreate --wait tarantool >/dev/null 2>&1
    before="$(value "box.space.dialog_messages:count()")"
    echo "[${wal}] сообщений до: ${before}, режим WAL: $(value "box.cfg.wal_mode")"
    mode_arg=worker client -d >/dev/null
    sleep "$load_seconds"
    docker kill -s KILL "$(compose ps -q tarantool)" >/dev/null
    killed="$(now)"
    docker wait "$client_name" >/dev/null
    docker rm "$client_name" >/dev/null
    TARANTOOL_WAL_MODE="$wal" compose up -d --no-deps tarantool >/dev/null 2>&1
    until [ "$(value "box.info.status" 2>/dev/null || true)" = "running" ]; do sleep 0.2; done
    ready="$(now)"
    recovery="$(awk -v a="$killed" -v b="$ready" 'BEGIN {printf "%.1f", b - a}')"
    after="$(value "box.space.dialog_messages:count()")"
    mode_arg=verify verification="$(client --rm)"
    echo "[${wal}] ${verification}; восстановление ${recovery} с; сообщений после: ${after}"
    lost="$(sed -n 's/.*потеряно подтверждённых \([0-9]*\).*/\1/p' <<< "$verification")"
    confirmed="$(sed -n 's/^подтверждено \([0-9]*\),.*/\1/p' <<< "$verification")"
    echo "| ${wal} | ${confirmed} | ${lost} | ${recovery} | ${after} |" >> "${results}/tarantool-durability.md"
    compose exec -T tarantool sh -c 'unset TT_INSTANCE_NAME TT_APP_NAME TT_CONFIG TT_WAL_MODE TT_MEMTX_MEMORY; PREFIX="$1" exec tarantool /opt/tarantool/default/purge-messages.lua' sh "dur:${run}" >/dev/null
done
compose up -d --no-deps --force-recreate --wait tarantool >/dev/null 2>&1
echo "Режим WAL возвращён: $(value "box.cfg.wal_mode"), сообщений: $(value "box.space.dialog_messages:count()")"
cat "${results}/tarantool-durability.md"
