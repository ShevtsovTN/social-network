#!/usr/bin/env bash
# Замер хранилища диалогов Citus в обход PHP (ДЗ «Применение In-Memory СУБД»). Через HTTP отправка упирается в 4 воркера
# php-fpm (см. dialog.sh), поэтому потолок самого хранилища виден только при нагрузке напрямую: pgbench из отдельного контейнера
# шлёт на координатор те же два запроса, что делает PdoMessageRepository (вставка сообщения и страница диалога на 50 записей).
# Выбор диалога тот же, что в dialog.js: 10% горячий диалог, 20% «Леди Гага», 70% фон — на тех же 2 млн сообщений сида.
# Стек поднят (`make bench-up`, воркеры 3 и 4 — профиль reshard), диалоги засеяны (`make seed-dialogs`).
# Параметры запросов — переменные pgbench без кавычек (в режиме prepared они становятся bind-параметрами).
# Выбор пары делает отдельный запрос по первичному ключу вспомогательной локальной таблицы на координаторе (pgbench не умеет
# выбирать из набора иначе). Он выполняется в каждой транзакции и входит в TPS, поэтому рядом с TPS выводится задержка самого
# запроса сообщений (pgbench -r): сравнивать хранилища по ней.
# Параметры: PHASE (по умолчанию citus), CLIENTS "8 32 128", DURATION 30, WARMUP 10 (секунды).
# Итоги: docs/homework-inmemory/results/<PHASE>/storage.md, storage-<операция>-c<N>.txt (полный вывод pgbench).
# Свои сообщения (метка load:<время>-pgbench) скрипт удаляет, вспомогательную таблицу удаляет.
set -euo pipefail
export LC_ALL=C

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
root="$(cd "${here}/../.." && pwd)"
phase="${PHASE:-citus}"
clients_list="${CLIENTS:-8 32 128}"
duration="${DURATION:-30}"
warmup="${WARMUP:-10}"
results="${root}/docs/homework-inmemory/results/${phase}"
stamp="$(date +%s)"
marker="load:${stamp}-pgbench"
scripts="$(mktemp -d)"

compose() { (cd "$root" && docker compose -f docker-compose.yaml --profile reshard "$@"); }
sql() { compose exec -T dialogs-coordinator sh -c 'psql -X -q -tA -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" -f -'; }
pgbench() {
    local seconds="$1" clients="$2" script="$3"
    compose run --rm --no-deps -T -v "${scripts}:/scripts:ro" --entrypoint pgbench dialogs-init \
        -n -r -M prepared -c "$clients" -j "$((clients < 8 ? clients : 8))" -f "/scripts/${script}.sql" -T "$seconds" 2>&1
}

[ "$(echo "SELECT count(*) FROM seed_dialog_roles" | sql | tr -d '\r')" -gt 0 ] \
    || { echo "Нет сида диалогов: выполните make seed-dialogs." >&2; exit 1; }
messages_before="$(echo "SELECT count(*) FROM dialog_messages" | sql | tr -d '\r')"

cleanup() {
    [ -z "${sampler_pid:-}" ] || kill "$sampler_pid" 2>/dev/null || true
    echo "DROP TABLE IF EXISTS bench_dialog_pick" | sql >/dev/null 2>&1 || true
    removed="$(echo "WITH removed AS (DELETE FROM dialog_messages WHERE text = '${marker}' RETURNING 1) SELECT count(*) FROM removed" | sql | tr -d '\r' || true)"
    echo "Удалено сообщений pgbench: ${removed:-?}"
    rm -rf "$scripts"
}
trap cleanup EXIT

mkdir -p "$results"

# 10 000 строк в пропорции перекоса: по 1000 на горячие пары (две пары), 2000 на «Леди Гагу» (по паре на собеседника),
# 7000 на фон (2000 пар повторяются). Номер строки выбирается равномерно, значит, и роль выбирается с нужной вероятностью.
echo "
DROP TABLE IF EXISTS bench_dialog_pick;
CREATE TABLE bench_dialog_pick AS
SELECT row_number() OVER () AS n, dialog_id, user_id, companion_id FROM (
    SELECT r.* FROM seed_dialog_roles r, generate_series(1, 1000) g WHERE r.role = 'hot' AND g.g <= 500
    UNION ALL
    (SELECT r.* FROM seed_dialog_roles r, generate_series(1, 1) g WHERE r.role = 'gaga' ORDER BY random() LIMIT 2000)
    UNION ALL
    (SELECT r.* FROM seed_dialog_roles r, generate_series(1, 4) g WHERE r.role = 'background' ORDER BY random() LIMIT 7000)
) AS picked;
ALTER TABLE bench_dialog_pick ADD PRIMARY KEY (n);
ANALYZE bench_dialog_pick;" | sql >/dev/null
rows="$(echo "SELECT count(*) FROM bench_dialog_pick" | sql | tr -d '\r')"

cat > "${scripts}/send.sql" <<SQL
\\set n random(1, ${rows})
SELECT dialog_id, user_id, companion_id FROM bench_dialog_pick WHERE n = :n \\gset
INSERT INTO dialog_messages (dialog_id, id, sender_id, recipient_id, text)
VALUES (:dialog_id, (lpad(to_hex((extract(epoch FROM clock_timestamp()) * 1000)::bigint), 12, '0') || '7' || substr(md5(random()::text), 1, 3) || '8' || substr(md5(random()::text), 1, 15))::uuid, :user_id, :companion_id, '${marker}');
SQL
cat > "${scripts}/list.sql" <<SQL
\\set n random(1, ${rows})
SELECT dialog_id FROM bench_dialog_pick WHERE n = :n \\gset
SELECT id, sender_id, recipient_id, text, created_at FROM dialog_messages WHERE dialog_id = :dialog_id ORDER BY id DESC LIMIT 50;
SQL

stats_file="$(mktemp)"
sampler_pid=""
echo "operation,clients,tps,statement_latency_ms,transaction_latency_ms,failed,coordinator_cpu_percent,worker_cpu_percent_avg" > "${results}/storage.csv"

for operation in send list; do
    for clients in $clients_list; do
        echo "${operation}: ${clients} клиентов, прогрев ${warmup} с, замер ${duration} с"
        pgbench "$warmup" "$clients" "$operation" >/dev/null
        : > "$stats_file"
        (
            sleep 5
            while true; do
                docker stats --no-stream --format '{{.Name}} {{.CPUPerc}}' | grep '^social-network-dialogs-' >> "$stats_file" || true
                sleep 2
            done
        ) &
        sampler_pid=$!
        output="$(pgbench "$duration" "$clients" "$operation")"
        kill "$sampler_pid" 2>/dev/null || true
        wait "$sampler_pid" 2>/dev/null || true
        sampler_pid=""
        echo "$output" > "${results}/storage-${operation}-c${clients}.txt"
        tps="$(awk '/^tps = /{print $3}' <<< "$output")"
        latency="$(awk '/^latency average = /{print $4}' <<< "$output")"
        failed="$(awk '/^number of failed transactions:/{print $5}' <<< "$output")"
        # Последняя строка блока «statement latencies» — запрос сообщений (перед ним \set и выбор пары).
        statement="$(awk '/statement latencies in milliseconds/{flag = 1; next} flag && NF {last = $1} END {print last}' <<< "$output")"
        [ -n "$tps" ] || { echo "$output" >&2; exit 1; }
        coordinator_cpu="$(awk '/coordinator/{sub("%", "", $2); s += $2; n++} END {printf "%.0f", n ? s / n : 0}' "$stats_file")"
        worker_cpu="$(awk '/worker/{sub("%", "", $2); s += $2; n++} END {printf "%.0f", n ? s / n : 0}' "$stats_file")"
        echo "${operation},${clients},${tps},${statement},${latency},${failed:-0},${coordinator_cpu},${worker_cpu}" >> "${results}/storage.csv"
        echo "  ${tps} tps, запрос ${statement} мс, транзакция ${latency} мс, ошибок ${failed:-0}, CPU координатора ${coordinator_cpu}%, воркера ${worker_cpu}%"
    done
done
rm -f "$stats_file"

{
    echo "# Замер хранилища диалогов в обход PHP: ${phase}"
    echo
    echo "- pgbench на координатор Citus (прогрев ${warmup} с, замер ${duration} с), узлов с шардами: $(echo "SELECT count(*) FROM pg_dist_node WHERE shouldhaveshards" | sql | tr -d '\r'), сообщений до замера: ${messages_before}"
    echo "- TPS включает запрос выбора пары (локальная таблица координатора); сравнивать по задержке запроса сообщений"
    echo "- CPU в процентах одного ядра (docker stats), среднее за замер"
    echo
    echo "| Операция | Клиентов | TPS | Запрос, мс | Транзакция, мс | Ошибок | CPU координатора, % | CPU воркера, % |"
    echo "|---|---|---|---|---|---|---|---|"
    awk -F, 'NR > 1 {printf "| %s | %s | %s | %s | %s | %s | %s | %s |\n", $1, $2, $3, $4, $5, $6, $7, $8}' "${results}/storage.csv"
} | tee "${results}/storage.md"
