#!/usr/bin/env bash
# Замер UDF Tarantool в обход PHP (ДЗ «Применение In-Memory СУБД»): те же операции, число клиентов и выбор диалогов, что у
# dialog-storage.sh для Citus. Нагрузку даёт dialog-storage.lua в отдельном контейнере (образ Tarantool, сеть compose) под
# пользователем приложения. Стек поднят (`make bench-up`), в Tarantool загружена копия сообщений (`make seed-dialogs-tarantool`),
# пары берутся из seed_dialog_roles в Citus (те же, что у замера Citus).
# Tarantool хранит всё в памяти, а отправка идёт на десятки тысяч сообщений в секунду, поэтому у send по умолчанию короткие
# интервалы, а свои сообщения (метка load:<время>-tarantool) удаляются после каждого прогона.
# Параметры: PHASE (по умолчанию tarantool; для режима WAL fsync — tarantool-fsync), CLIENTS "8 32 128", PROCS 4 (процессов
# клиента), DURATION 30 и WARMUP 10 (секунды, list), SEND_DURATION 10 и SEND_WARMUP 3 (send).
# Итоги: docs/homework-inmemory/results/<PHASE>/storage.md, storage.csv, storage-<операция>-c<N>.txt.
set -euo pipefail
export LC_ALL=C

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
root="$(cd "${here}/../.." && pwd)"
phase="${PHASE:-tarantool}"
clients_list="${CLIENTS:-8 32 128}"
procs="${PROCS:-4}"
list_duration="${DURATION:-30}"
list_warmup="${WARMUP:-10}"
send_duration="${SEND_DURATION:-10}"
send_warmup="${SEND_WARMUP:-3}"
results="${root}/docs/homework-inmemory/results/${phase}"
stamp="$(date +%s)"
marker="load:${stamp}-tarantool"
data="$(mktemp -d)"
client_name="social-network-tarantool-bench-client"
network="${COMPOSE_NETWORK:-social-network_backend}"

compose() { (cd "$root" && docker compose -f docker-compose.yaml --profile reshard "$@"); }
value() { echo "return $1" | compose exec -T tarantool console | sed -n 2p | sed 's/^- //' | tr -d '\r'; }
purge() {
    compose exec -T tarantool sh -c 'unset TT_INSTANCE_NAME TT_APP_NAME TT_CONFIG TT_WAL_MODE TT_MEMTX_MEMORY; PREFIX="$1" exec tarantool /opt/tarantool/default/purge-messages.lua' sh "$1" | tr -d '\r'
}
user="$(compose exec -T tarantool printenv TARANTOOL_USER | tr -d '\r')"
password="$(compose exec -T tarantool printenv TARANTOOL_PASSWORD | tr -d '\r')"

sampler_pid=""
cleanup() {
    [ -z "$sampler_pid" ] || kill "$sampler_pid" 2>/dev/null || true
    docker rm -f "$client_name" >/dev/null 2>&1 || true
    echo "Удалено сообщений замера: $(purge "$marker" || echo '?')"
    rm -rf "$data"
}
trap cleanup EXIT

mkdir -p "$results"
messages_before="$(value "box.space.dialog_messages:count()")"
wal_mode="$(value "box.cfg.wal_mode")"
memtx_memory="$(value "box.cfg.memtx_memory")"

# Те же 10 000 строк в пропорции перекоса, что в dialog-storage.sh: горячие пары (1000), «Леди Гага» (2000), фон (7000).
compose exec -T dialogs-coordinator sh -c 'psql -X -q -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" -f -' > "${data}/pick.tsv" <<'SQL'
COPY (
    SELECT dialog_id, user_id, companion_id FROM (
        SELECT r.* FROM seed_dialog_roles r, generate_series(1, 1000) g WHERE r.role = 'hot' AND g.g <= 500
        UNION ALL
        (SELECT r.* FROM seed_dialog_roles r WHERE r.role = 'gaga' ORDER BY random() LIMIT 2000)
        UNION ALL
        (SELECT r.* FROM seed_dialog_roles r, generate_series(1, 4) g WHERE r.role = 'background' ORDER BY random() LIMIT 7000)
    ) AS picked
) TO STDOUT;
SQL
[ "$(wc -l < "${data}/pick.tsv")" -ge 9000 ] || { echo "Выборка пар пуста: выполните make seed-dialogs." >&2; exit 1; }

echo "operation,clients,tps,avg_ms,p50_ms,p95_ms,p99_ms,max_ms,failed,tarantool_cpu_percent,client_cpu_percent" > "${results}/storage.csv"
stats_file="$(mktemp)"

for operation in send list; do
    if [ "$operation" = "send" ]; then warmup="$send_warmup"; duration="$send_duration"; else warmup="$list_warmup"; duration="$list_duration"; fi
    for clients in $clients_list; do
        echo "${operation}: ${clients} клиентов, ${procs} процессов клиента, прогрев ${warmup} с, замер ${duration} с"
        rm -f "${data}"/out-*.json
        : > "$stats_file"
        (
            sleep $((warmup + 2))
            while true; do
                docker stats --no-stream --format '{{.Name}} {{.CPUPerc}}' | grep -E "^(social-network-tarantool-1|${client_name}) " >> "$stats_file" || true
                sleep 2
            done
        ) &
        sampler_pid=$!
        # Общее для процессов время старта: контейнер и соединения успевают подняться до прогрева.
        start="$(( $(date +%s) + 4 ))"
        docker run --rm --name "$client_name" --network "$network" -v "${here}:/bench:ro" -v "${data}:/data" \
            -e OPERATION="$operation" -e CLIENTS="$clients" -e PROCS="$procs" -e WARMUP="$warmup" -e DURATION="$duration" \
            -e START="$start" -e MARKER="$marker" -e TARANTOOL_HOST=tarantool -e TARANTOOL_PORT=3301 \
            -e TARANTOOL_USER="$user" -e TARANTOOL_PASSWORD="$password" --entrypoint sh tarantool/tarantool:3.9.0 -c '
                unset TT_INSTANCE_NAME TT_APP_NAME TT_CONFIG TT_WAL_MODE TT_MEMTX_MEMORY
                for index in $(seq 1 "$PROCS"); do tarantool /bench/dialog-storage.lua worker "$index" & done
                wait
                tarantool /bench/dialog-storage.lua merge' > "${data}/merged.txt"
        kill "$sampler_pid" 2>/dev/null || true
        wait "$sampler_pid" 2>/dev/null || true
        sampler_pid=""
        read -r tps avg p50 p95 p99 max failed < "${data}/merged.txt"
        cp "${data}/merged.txt" "${results}/storage-${operation}-c${clients}.txt"
        server_cpu="$(awk '/tarantool-1/{sub("%", "", $2); s += $2; n++} END {printf "%.0f", n ? s / n : 0}' "$stats_file")"
        client_cpu="$(awk -v n="$client_name" '$1 == n {sub("%", "", $2); s += $2; c++} END {printf "%.0f", c ? s / c : 0}' "$stats_file")"
        echo "${operation},${clients},${tps},${avg},${p50},${p95},${p99},${max},${failed},${server_cpu},${client_cpu}" >> "${results}/storage.csv"
        echo "  ${tps} tps, средняя ${avg} мс (p50 ${p50}, p95 ${p95}, p99 ${p99}, max ${max}), ошибок ${failed}, CPU Tarantool ${server_cpu}%, клиента ${client_cpu}%"
        # Отправленные сообщения удаляются сразу: память Tarantool ограничена.
        [ "$operation" != "send" ] || purge "$marker" >/dev/null
    done
done
rm -f "$stats_file"

{
    echo "# Замер хранилища диалогов в обход PHP: ${phase}"
    echo
    echo "- Tarantool, режим WAL ${wal_mode}, memtx_memory ${memtx_memory} байт, сообщений до замера: ${messages_before}; клиент Lua (${procs} процессов, по файберу на клиента, под пользователем приложения), send: прогрев ${send_warmup} с и замер ${send_duration} с, list: ${list_warmup} и ${list_duration} с"
    echo "- Задержка — полный вызов UDF с клиентской стороны (как «запрос» у pgbench); p50, p95 и p99 по гистограмме с шагом 10 мкс"
    echo "- CPU в процентах одного ядра (docker stats), среднее за замер"
    echo
    echo "| Операция | Клиентов | TPS | Средняя, мс | p50 | p95 | p99 | max | Ошибок | CPU Tarantool, % | CPU клиента, % |"
    echo "|---|---|---|---|---|---|---|---|---|---|---|"
    awk -F, 'NR > 1 {printf "| %s | %s | %s | %s | %s | %s | %s | %s | %s | %s | %s |\n", $1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11}' "${results}/storage.csv"
} | tee "${results}/storage.md"
