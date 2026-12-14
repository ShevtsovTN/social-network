#!/usr/bin/env bash
# Замер диалогов через HTTP (ДЗ «Применение In-Memory СУБД»): один и тот же набор прогонов k6 для любого хранилища сообщений,
# чтобы сравнивать «до» (Citus) и «после» (Tarantool) без различий в методике.
# Стек поднят через `make bench-up` (воркеры 3 и 4 кластера Citus — профиль reshard), диалоги засеяны (`make seed-dialogs`),
# есть dialog-users.csv (`make bench-dialog-users`). Нагрузку даёт k6 (dialog.js): выбор диалога с перекосом сида
# (10% горячий диалог, 20% «Леди Гага», остальное фон).
# Прогоны каждого приложения, по порядку:
#   max-send-vN / max-list-vN  N виртуальных пользователей без пауз: пропускная способность отправки и чтения по отдельности
#   rate-sS-lL                 постоянный поток S отправок и L чтений в секунду, не зависящий от скорости ответов
#                              (при перегрузке растут задержки и dropped_iterations, а не снижается нагрузка)
# Параметры через окружение:
#   PHASE      обязателен: имя фазы (например, citus); итоги в docs/homework-inmemory/results/<PHASE>/
#   STORAGE    хранилище сообщений: citus (по умолчанию) или tarantool. Должно совпадать с DIALOGS_STORAGE php-контейнеров
#              (стек для tarantool: DIALOGS_STORAGE=tarantool make bench-up), иначе скрипт останавливается
#   APPS       "native symfony"
#   MAX_LEVELS "8 32"            число виртуальных пользователей для max-прогонов
#   RATES      "200:100 400:200 800:400 1600:800 2400:1200"   пары «отправок:чтений в секунду» для rate-прогонов
#   DURATION   30s, WARMUP 10s
# Каждая отправка пишет сообщение с меткой load:<время>-…; скрипт удаляет только свои метки, чтобы размер набора данных
# не менялся и совпадал в обоих хранилищах: у Citus в конце замера, у Tarantool после каждого прогона (он хранит всё в
# памяти, а отправки через HTTP за прогон заметно её заполняют).
# Если замер сделан с профилем monitoring, это нужно указать в отчёте.
set -euo pipefail
export LC_ALL=C

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
root="$(cd "${here}/../.." && pwd)"
phase="${PHASE:?укажите PHASE, например PHASE=citus}"
storage="${STORAGE:-citus}"
apps="${APPS:-native symfony}"
max_levels="${MAX_LEVELS:-8 32}"
rates="${RATES:-200:100 400:200 800:400 1600:800 2400:1200}"
duration="${DURATION:-30s}"
warmup="${WARMUP:-10s}"
results="${root}/docs/homework-inmemory/results/${phase}"
stamp="$(date +%s)"

declare -A ports=([native]="${NATIVE_PORT:-8081}" [symfony]="${SYMFONY_PORT:-8082}")

case "$storage" in
    citus | tarantool) ;;
    *) echo "Неизвестное хранилище: ${storage} (citus или tarantool)." >&2; exit 1 ;;
esac
[ -s "${here}/dialog-users.csv" ] || { echo "Нет dialog-users.csv: выполните make bench-dialog-users." >&2; exit 1; }

compose() { (cd "$root" && docker compose -f docker-compose.yaml --profile reshard "$@"); }
sql() { compose exec -T dialogs-coordinator sh -c 'psql -X -q -tA -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" -f -'; }

# Приложения должны работать с тем хранилищем, которое подписано в результатах: иначе замер «tarantool» окажется замером Citus.
for app in $apps; do
    actual="$(docker exec "$(compose ps -q "php-${app}")" printenv DIALOGS_STORAGE 2>/dev/null || true)"
    [ "${actual:-citus}" = "$storage" ] \
        || { echo "php-${app} работает с DIALOGS_STORAGE=${actual:-citus}, а замер для ${storage}: пересоздайте стек (DIALOGS_STORAGE=${storage} make bench-up)." >&2; exit 1; }
done

tarantool_console() { compose exec -T tarantool console; }
# Скаляр из Lua-выражения Tarantool: консоль печатает YAML («---», значение, «...»).
tarantool_value() { echo "return $1" | tarantool_console | sed -n 2p | sed 's/^- //' | tr -d '\r'; }
# Удаляет сообщения с метками этого замера (по префиксу текста); печатает число удалённых.
purge_markers() {
    if [ "$storage" = "citus" ]; then
        echo "WITH removed AS (DELETE FROM dialog_messages WHERE text LIKE '$1%' RETURNING 1) SELECT count(*) FROM removed" | sql | tr -d '\r'
    else
        compose exec -T tarantool sh -c 'unset TT_INSTANCE_NAME TT_APP_NAME TT_CONFIG TT_WAL_MODE TT_MEMTX_MEMORY; PREFIX="$1" exec tarantool /opt/tarantool/default/purge-messages.lua' sh "$1" | tr -d '\r'
    fi
}
count_messages() {
    if [ "$storage" = "citus" ]; then
        echo "SELECT count(*) FROM dialog_messages" | sql | tr -d '\r'
    else
        tarantool_value "box.space.dialog_messages:count()"
    fi
}

if [ "$storage" = "citus" ]; then
    topology="воркеров в кластере: $(echo "SELECT count(*) FROM pg_dist_node WHERE isactive AND shouldhaveshards" | sql | tr -d '\r')"
else
    topology="режим WAL: $(tarantool_value "box.cfg.wal_mode"), memtx_memory: $(tarantool_value "box.cfg.memtx_memory") байт"
fi

mkdir -p "$results"

# Свежие воркеры php-fpm и nginx вместе (адрес апстрима, см. feed.sh): первый запрос после пересоздания хранилища не должен
# попасть в мёртвое постоянное соединение.
compose restart php-native php-symfony nginx-native nginx-symfony >/dev/null 2>&1
sleep 3

check_routing() {
    local app="$1" headers has_cache_control
    headers="$(curl -s -D - -o /dev/null "http://127.0.0.1:${ports[$app]}/routing-check" | tr -d '\r')"
    grep -q '^HTTP/[0-9.]* 404' <<< "$headers" || { echo "Приложение ${app} не отвечает на порту ${ports[$app]}." >&2; exit 1; }
    has_cache_control="$(grep -ci '^cache-control:' <<< "$headers" || true)"
    case "$app" in
        native) [ "$has_cache_control" = "0" ] ;;
        symfony) [ "$has_cache_control" != "0" ] ;;
    esac || { echo "Порт ${app} ведёт не в контейнер ${app}: перезапустите nginx вместе с php." >&2; exit 1; }
}
for app in $apps; do
    check_routing "$app"
done

messages_before="$(count_messages)"

stats_log="${results}/docker-stats.log"
: > "$stats_log"
(
    while true; do
        date +%T
        docker stats --no-stream --format '{{.Name}} cpu={{.CPUPerc}} mem={{.MemUsage}}' \
            | grep -E 'dialogs|tarantool|php|nginx' || true
        sleep 5
    done >> "$stats_log" 2>&1
) &
sampler_pid=$!

cleanup() {
    kill "$sampler_pid" 2>/dev/null || true
    local removed
    removed="$(purge_markers "load:${stamp}-" || true)"
    echo "Удалено сообщений с метками этого прогона: ${removed:-?}"
}
trap cleanup EXIT

k6() {
    docker run --rm --network host --user "$(id -u):$(id -g)" \
        -v "${here}:/bench:ro" -v "${results}:/results" \
        grafana/k6:1.3.0 run --quiet "$@" /bench/dialog.js
}

# $1 приложение, $2 имя прогона, остальное — параметры k6 (-e ...). Прогрев на том же уровне, итог прогрева не сохраняется.
measure() {
    local app="$1" name="$2"
    shift 2
    local base_url="http://127.0.0.1:${ports[$app]}"
    echo "${app} ${name}: прогрев ${warmup}, замер ${duration}"
    echo "# ${app} ${name}" >> "$stats_log"
    k6 -e BASE_URL="$base_url" -e RUN="${stamp}-w-${app}-${name}" -e DURATION="$warmup" "$@" >/dev/null
    k6 -e BASE_URL="$base_url" -e RUN="${stamp}-${app}-${name}" -e DURATION="$duration" \
        -e SUMMARY="/results/${app}-${name}.txt" "$@" | tee -a "${results}/summary.txt"
    # Tarantool держит всё в памяти: метки прогона удаляются сразу (вне замера), иначе память кончится к середине серии.
    if [ "$storage" = "tarantool" ]; then
        purge_markers "load:${stamp}-" >/dev/null
    fi
}

: > "${results}/summary.txt"
for app in $apps; do
    for vus in $max_levels; do
        measure "$app" "max-send-v${vus}" -e MODE=max -e OPERATION=send -e VUS="$vus"
        measure "$app" "max-list-v${vus}" -e MODE=max -e OPERATION=list -e VUS="$vus"
    done
    for pair in $rates; do
        measure "$app" "rate-s${pair%%:*}-l${pair##*:}" -e MODE=rate -e SEND_RPS="${pair%%:*}" -e LIST_RPS="${pair##*:}"
    done
done

{
    echo "# Замер диалогов через HTTP: ${phase}"
    echo
    echo "- Хранилище: ${storage}; ${topology}; сообщений до замера: ${messages_before}"
    echo "- Прогрев ${warmup}, замер ${duration}, k6 1.3.0 на хосте (--network host), стек bench"
    echo "- Лимиты php: 2 CPU и 512 МБ на приложение, php-fpm static, 4 воркера"
    echo
    echo '```'
    for app in $apps; do
        for file in "${results}/${app}-"*.txt; do
            printf '%-28s %s\n' "$(basename "$file" .txt)" "$(cat "$file")"
        done
    done
    echo '```'
} > "${results}/summary.md"

echo "Готово: ${results}"
