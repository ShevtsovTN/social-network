#!/usr/bin/env bash
# Замер обновления ленты по WebSocket (ДЗ «Онлайн-обновление ленты») в обоих приложениях через k6.
# Стек поднят через `make bench-up`, БД заполнена (`make seed`, `make seed-feed`).
# Параметры через окружение:
#   PHASE              имя замера (bench): итоги в docs/homework-realtime/results/<PHASE>/
#   APPS               "native symfony"
#   LEVELS             "соединения:процессы-WebSocket:постов-в-секунду ...", по умолчанию
#                      "100:1:10 800:1:10 800:1:100 1000:1:10 1600:2:10 2400:3:10 2400:3:100"
#   DURATION           30 (секунд нагрузки на уровень), RAMP 10 (секунд на открытие соединений)
#   CELEBRITY_WORKERS  "1 4" (число воркеров ленты в замере «эффекта Леди Гаги»), ITERATIONS 20
# Скрипт добавляет в friendships подписки своих слушателей на 10 авторов без подписчиков, а после замера удаляет их
# и свои посты и сбрасывает Redis (кэш пересобирается из БД). Число процессов возвращает к одному.
set -euo pipefail
export LC_ALL=C
# Скрипт пересоздаёт контейнеры: без этого compose взял бы образ dev, в котором без bind mount нет кода.
export PHP_BUILD_TARGET=bench

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
root="$(cd "${here}/../.." && pwd)"
phase="${PHASE:-bench}"
apps="${APPS:-native symfony}"
levels="${LEVELS:-100:1:10 800:1:10 800:1:100 1000:1:10 1600:2:10 2400:3:10 2400:3:100}"
duration="${DURATION:-30}"
ramp="${RAMP:-10}"
celebrity_workers="${CELEBRITY_WORKERS:-1 4}"
iterations="${ITERATIONS:-20}"
authors_count=10
results="${root}/docs/homework-realtime/results/${phase}"
data="${here}/realtime-data.json"

declare -A ports=([native]="${NATIVE_PORT:-8081}" [symfony]="${SYMFONY_PORT:-8082}")

listeners=0
for level in $levels; do
    [[ "$level" =~ ^[0-9]+:[0-9]+:[0-9]+$ ]] || { echo "Уровень ${level}: ожидается соединения:процессы:постов-в-секунду." >&2; exit 1; }
    [ "${level%%:*}" -le "$listeners" ] || listeners="${level%%:*}"
done

secret="${AUTH_TOKEN_SECRET:-}"
if [ -z "$secret" ] && [ -f "${root}/.env" ]; then
    secret="$(grep -E '^AUTH_TOKEN_SECRET=' "${root}/.env" | tail -n1 | cut -d= -f2-)"
fi
[ -n "$secret" ] || { echo "Не задан AUTH_TOKEN_SECRET (ни в окружении, ни в .env)." >&2; exit 1; }

compose() { (cd "$root" && docker compose -f docker-compose.yaml "$@"); }
sql() { compose exec -T postgres sh -c 'psql -X -q -tA -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" -f -' <<< "$1"; }

for app in $apps; do
    curl -s -o /dev/null "http://127.0.0.1:${ports[$app]}/routing-check" || { echo "Приложение ${app} не отвечает: выполните make bench-up." >&2; exit 1; }
done

mkdir -p "$results"

# Авторы — пользователи, у которых нет подписчиков: их подписчиками станут только слушатели замера.
# Слушатели — другие такие же пользователи; слушатель i подписывается на автора i % ${authors_count}.
picked="$(sql "SELECT id FROM users u WHERE NOT EXISTS (SELECT 1 FROM friendships f WHERE f.friend_id = u.id) ORDER BY id LIMIT $((authors_count + listeners));")"
[ "$(wc -l <<< "$picked")" -eq $((authors_count + listeners)) ] || { echo "Не хватает пользователей без подписчиков." >&2; exit 1; }
authors="$(head -n "$authors_count" <<< "$picked")"
listener_ids="$(tail -n "$listeners" <<< "$picked")"
author_list="$(sed "s/.*/'&'/" <<< "$authors" | paste -sd,)"

celebrity="$(sql "SELECT friend_id FROM friendships GROUP BY friend_id ORDER BY count(*) DESC LIMIT 1;")"
[ -n "$celebrity" ] || { echo "Таблица friendships пуста: выполните make seed-feed." >&2; exit 1; }
last_follower="$(sql "SELECT user_id FROM friendships WHERE friend_id = '${celebrity}' ORDER BY user_id DESC LIMIT 1;")"
celebrity_followers="$(sql "SELECT count(*) FROM friendships WHERE friend_id = '${celebrity}';")"

stats_pid=""
cleanup() {
    [ -z "$stats_pid" ] || kill "$stats_pid" 2>/dev/null || true
    echo "Очистка: подписки и посты замера, Redis, по одному процессу"
    sql "DELETE FROM friendships WHERE friend_id IN (${author_list});
         DELETE FROM posts WHERE text LIKE 'bench-realtime %';" >/dev/null || true
    compose exec -T redis redis-cli FLUSHALL >/dev/null || true
    for app in $apps; do
        compose up -d --no-build --no-deps --scale "ws-${app}=1" --scale "worker-${app}=1" "ws-${app}" "worker-${app}" >/dev/null 2>&1 || true
    done
    rm -f "$data"
}
trap cleanup EXIT

values="$(awk -v n="$authors_count" -v authors="$(paste -sd' ' <<< "$authors")" \
    'BEGIN {split(authors, a, " ")} {printf "%s(\047%s\047,\047%s\047)", (NR > 1 ? "," : ""), $0, a[(NR - 1) % n + 1]}' <<< "$listener_ids")"
sql "INSERT INTO friendships (user_id, friend_id) VALUES ${values};" >/dev/null

# Токены считаются тем же HMAC, что в обоих приложениях: логин через argon2 для тысяч пользователей занял бы минуты.
printf '%s\n%s\n%s\n%s\n' "$(paste -sd' ' <<< "$authors")" "$(paste -sd' ' <<< "$listener_ids")" "$celebrity" "$last_follower" \
    | docker run --rm -i -e SECRET="$secret" php:8.4.26-cli php -r '
        $secret = getenv("SECRET");
        $token = fn (string $id): string => "v1." . $id . "." . hash_hmac("sha256", $id, $secret);
        [$authors, $listeners, $celebrity, $last] = array_map("trim", file("php://stdin"));
        echo json_encode([
            "authors" => array_map(fn (string $id): array => ["token" => $token($id)], explode(" ", $authors)),
            "listeners" => array_map(fn (string $id): array => ["token" => $token($id)], explode(" ", $listeners)),
            "celebrity" => ["token" => $token($celebrity), "lastFollowerToken" => $token($last)],
        ]);' > "$data"

k6() {
    docker run --rm --network host --user "$(id -u):$(id -g)" \
        -v "${here}:/bench:ro" -v "${results}:/results" \
        grafana/k6:1.3.0 run --quiet --log-output=none "$@" /bench/realtime.js
}

# Число процессов; пересоздание даёт каждому уровню свежие процессы, пауза — nginx обновляет их адреса.
processes() {
    local service="$1" count="$2"
    compose up -d --no-build --no-deps --force-recreate --wait --scale "${service}=${count}" "$service" >/dev/null 2>&1
    sleep 8
    # Процесс, не сумевший запуститься, docker перезапускает по кругу: замер на нём не имеет смысла.
    [ "$(compose ps --format '{{.State}}' "$service" | grep -c '^running$')" = "$count" ] \
        || { echo "Сервис ${service} не запустился в ${count} экземплярах (docker compose logs ${service})." >&2; exit 1; }
}

# CPU и память контейнеров каждые 2 с; в resources.csv попадают максимумы за уровень.
resources_csv="${results}/resources.csv"
echo "run,service,max_cpu_percent,max_memory_mib" > "$resources_csv"
sample_start() {
    : > "${results}/.stats"
    (while true; do
        docker stats --no-stream --format '{{.Name}} {{.CPUPerc}} {{.MemUsage}}' \
            | grep -E "(ws|worker)-${1}-|rabbitmq|postgres-1|nginx-${1}-|php-${1}-" >> "${results}/.stats" || true
        sleep 1
    done) &
    stats_pid=$!
}
sample_stop() {
    kill "$stats_pid" 2>/dev/null || true
    wait "$stats_pid" 2>/dev/null || true
    stats_pid=""
    awk -v run="$1" '{
        service = $1; sub(/^social-network-/, "", service); sub(/-[0-9]+$/, "", service)
        cpu = $2; sub(/%/, "", cpu)
        memory = $3; unit = memory; sub(/[0-9.]+/, "", unit); sub(/[A-Za-z]+$/, "", memory)
        if (unit == "GiB") memory *= 1024
        if (cpu + 0 > c[service]) c[service] = cpu + 0
        if (memory + 0 > m[service]) m[service] = memory + 0
    } END {for (s in c) printf "%s,%s,%.0f,%.0f\n", run, s, c[s], m[s]}' "${results}/.stats" | sort >> "$resources_csv"
    rm -f "${results}/.stats"
}

load_csv="${results}/load.csv"
echo "app,ws_processes,rate,connections,opened,rejected,dropped,posts,delivered,expected,p50_ms,p95_ms,p99_ms,max_ms" > "$load_csv"

for app in $apps; do
    base_url="http://127.0.0.1:${ports[$app]}"
    compose exec -T redis redis-cli FLUSHALL >/dev/null
    processes "worker-${app}" 1
    echo "${app}: ленты ${listeners} слушателей"
    filled="$(k6 -e MODE=fill -e BASE_URL="$base_url" -e CONNECTIONS="$listeners")"
    [ "$filled" = "${listeners},0" ] || { echo "Заполнение лент не завершилось штатно: ${filled}." >&2; exit 1; }

    for level in $levels; do
        IFS=: read -r connections replicas rate <<< "$level"
        run="load-${app}-c${connections}-ws${replicas}-r${rate}"
        processes "ws-${app}" "$replicas"
        sample_start "$app"
        row="$(k6 -e MODE=load -e BASE_URL="$base_url" -e CONNECTIONS="$connections" -e RATE="$rate" \
            -e DURATION="$duration" -e RAMP="$ramp" -e SUMMARY="/results/${run}.json")"
        sample_stop "$run"
        echo "${app},${replicas},${rate},${row}" | tee -a "$load_csv"
    done
    processes "ws-${app}" 1
done

celebrity_csv="${results}/celebrity.csv"
echo "app,workers,celebrity_followers,opened,posts,ordinary_count,ordinary_p50_ms,ordinary_p95_ms,ordinary_p99_ms,ordinary_max_ms,celebrity_count,celebrity_p50_ms,celebrity_p95_ms,celebrity_p99_ms,celebrity_max_ms" > "$celebrity_csv"

for app in $apps; do
    for workers in $celebrity_workers; do
        run="celebrity-${app}-workers${workers}"
        processes "worker-${app}" "$workers"
        sample_start "$app"
        row="$(k6 -e MODE=celebrity -e BASE_URL="http://127.0.0.1:${ports[$app]}" -e ITERATIONS="$iterations" -e RAMP="$ramp" \
            -e SUMMARY="/results/${run}.json")"
        sample_stop "$run"
        echo "${app},${workers},${celebrity_followers},${row}" | tee -a "$celebrity_csv"
    done
    processes "worker-${app}" 1
done

echo "Готово: ${results}"
