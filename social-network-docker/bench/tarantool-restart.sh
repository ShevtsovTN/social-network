#!/usr/bin/env bash
# Поведение приложения при перезапуске Tarantool под нагрузкой (ДЗ «Применение In-Memory СУБД»): k6 шлёт 200 отправок и 100
# чтений в секунду в одно приложение, через RESTART_AFTER секунд Tarantool перезапускается (docker restart: SIGTERM, затем
# запуск с восстановлением из snapshot и WAL). Скрипт считает ошибки по времени относительно перезапуска, время до готовности
# и сверяет: каждое подтверждённое (204) сообщение должно быть в Tarantool.
# Стек в режиме bench с DIALOGS_STORAGE=tarantool. Параметры: APP (native|symfony, по умолчанию native), DURATION 60, RESTART_AFTER 20.
# Итоги: docs/homework-inmemory/results/tarantool-restart-<приложение>/summary.md и requests.log.
set -euo pipefail
export LC_ALL=C
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
root="$(cd "${here}/../.." && pwd)"
app="${APP:-native}"
duration="${DURATION:-60}"
restart_after="${RESTART_AFTER:-20}"
results="${root}/docs/homework-inmemory/results/tarantool-restart-${app}"
stamp="$(date +%s)"
run="restart-${stamp}"
declare -A ports=([native]="${NATIVE_PORT:-8081}" [symfony]="${SYMFONY_PORT:-8082}")
compose() { (cd "$root" && docker compose -f docker-compose.yaml "$@"); }
value() { echo "return $1" | compose exec -T tarantool console | sed -n 2p | sed 's/^- //' | tr -d '\r'; }
now_ms() { date +%s%3N; }

[ "$(docker exec "$(compose ps -q "php-${app}")" printenv DIALOGS_STORAGE)" = "tarantool" ] \
    || { echo "php-${app} не работает с DIALOGS_STORAGE=tarantool." >&2; exit 1; }
mkdir -p "$results"
rm -f "${results}/requests.log"
compose restart "php-${app}" "nginx-${app}" >/dev/null 2>&1
sleep 3
before="$(value "box.space.dialog_messages:count()")"

docker run -d --name social-network-restart-k6 --network host --user "$(id -u):$(id -g)" -v "${here}:/bench:ro" -v "${results}:/results" \
    grafana/k6:1.3.0 run --quiet --log-output=file=/results/requests.log --log-format raw \
    -e BASE_URL="http://127.0.0.1:${ports[$app]}" -e RUN="$run" -e DURATION="${duration}s" -e LOG=1 -e SEND_RPS=200 -e LIST_RPS=100 \
    /bench/dialog.js >/dev/null
trap 'docker rm -f social-network-restart-k6 >/dev/null 2>&1 || true' EXIT
sleep "$restart_after"
restart_started="$(now_ms)"
compose restart tarantool >/dev/null 2>&1
restart_returned="$(now_ms)"
until [ "$(value "box.info.status" 2>/dev/null || true)" = "running" ]; do sleep 0.2; done
ready="$(now_ms)"
docker wait social-network-restart-k6 >/dev/null
docker rm social-network-restart-k6 >/dev/null

acked="$(awk '$1 == "REQ" && $3 == "send" && $4 == 204' "${results}/requests.log" | wc -l)"
found="$(compose exec -T tarantool sh -c 'unset TT_INSTANCE_NAME TT_APP_NAME TT_CONFIG TT_WAL_MODE TT_MEMTX_MEMORY; COUNT_ONLY=1 PREFIX="$1" exec tarantool /opt/tarantool/default/purge-messages.lua' sh "load:${run}" | tr -d '\r')"
compose exec -T tarantool sh -c 'unset TT_INSTANCE_NAME TT_APP_NAME TT_CONFIG TT_WAL_MODE TT_MEMTX_MEMORY; PREFIX="$1" exec tarantool /opt/tarantool/default/purge-messages.lua' sh "load:${run}" >/dev/null

# Ошибки: статус, не равный 204 у send и 200 у list. Время — миллисекунды от начала перезапуска.
awk -v t0="$restart_started" '
    $1 == "REQ" {
        ok = ($3 == "send" && $4 == 204) || ($3 == "list" && $4 == 200)
        total++
        if (!ok) { failed++; status[$4]++; rel = $2 - t0; if (first == "" || rel < first) first = rel; if (rel > last) last = rel }
    }
    END {
        printf "запросов %d, ошибок %d\n", total, failed
        for (s in status) printf "  статус %s: %d\n", s, status[s]
        if (failed > 0) printf "первая ошибка через %d мс после начала перезапуска, последняя через %d мс\n", first, last
    }' "${results}/requests.log" > "${results}/errors.txt"
{
    echo "# Перезапуск Tarantool под нагрузкой (${app}, 200 отправок и 100 чтений в секунду, docker restart на ${restart_after}-й секунде)"
    echo
    echo "- Сообщений в Tarantool до: ${before}; команда restart выполнялась $((restart_returned - restart_started)) мс, готовность (status running) через $((ready - restart_started)) мс после её начала"
    echo "- Подтверждено отправок (204): ${acked}; найдено в Tarantool: ${found}$( [ "$found" -ge "$acked" ] && echo " (подтверждённых потерь нет)" || echo " (ПОТЕРЯНО $((acked - found)))")"
    echo
    echo '```'
    cat "${results}/errors.txt"
    echo '```'
} | tee "${results}/summary.md"
