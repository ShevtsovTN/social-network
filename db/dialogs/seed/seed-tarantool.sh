#!/usr/bin/env bash
# Копирует сообщения диалогов из кластера Citus в Tarantool (ДЗ «Применение In-Memory СУБД»): те же строки без изменений,
# чтобы замеры «до» и «после» шли на одном наборе данных. Источник — Citus (он остаётся источником набора данных),
# Tarantool — копия, которую можно пересоздать. Нужны: стек поднят (воркеры Citus, профиль reshard, и Tarantool), диалоги засеяны
# (make seed-dialogs). Непустой space без REPLACE=1 — ошибка; REPLACE=1 очищает space перед загрузкой.
# Загрузка идёт потоком: COPY на координаторе → stdin загрузчика внутри контейнера Tarantool (load-messages.lua, под admin,
# пакетами в обход UDF). После загрузки сверка: make verify-dialogs-tarantool.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
cd "$root"

docker compose exec -T dialogs-coordinator sh -c 'psql -X -q -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" -f -' <<'SQL' \
    | docker compose exec -T -e REPLACE="${REPLACE:-0}" -e BATCH="${BATCH:-2000}" tarantool sh -c \
        'unset TT_INSTANCE_NAME TT_APP_NAME TT_CONFIG TT_WAL_MODE TT_MEMTX_MEMORY; exec tarantool /opt/tarantool/default/load-messages.lua'
COPY (
    SELECT dialog_id, id, sender_id, recipient_id, text, round(extract(epoch FROM created_at) * 1000000)::bigint
    FROM dialog_messages
) TO STDOUT;
SQL
