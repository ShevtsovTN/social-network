#!/usr/bin/env bash
# Сверяет копию в Tarantool с Citus (после make seed-dialogs-tarantool): число сообщений, контрольную сумму всех строк
# и страницы 300 диалогов выборки (горячий, «Леди Гага», фон), прочитанные через UDF dialogs.list: первая страница и страница по
# курсору. Код выхода 0 — совпало, 1 — есть расхождения. Подробности в verify-messages.lua.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
cd "$root"

citus() { docker compose exec -T dialogs-coordinator sh -c 'psql -X -q -tA -F"|" -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" -f -'; }

summary="$(citus <<'SQL'
SELECT count(*),
       sum(('x' || substr(md5(dialog_id::text || '|' || id::text || '|' || sender_id::text || '|' || recipient_id::text || '|'
                              || text || '|' || round(extract(epoch FROM created_at) * 1000000)::bigint::text), 1, 8))::bit(32)::bigint)
FROM dialog_messages;
SQL
)"
expected_count="${summary%%|*}"
expected_sum="${summary##*|}"

ids="$(citus <<'SQL' | tr -d '\r'
SELECT string_agg(quote_literal(dialog_id::text), ',') FROM (
    SELECT dialog_id FROM seed_dialog_roles WHERE role = 'hot'
    UNION
    (SELECT dialog_id FROM seed_dialog_roles WHERE role = 'gaga' ORDER BY md5(dialog_id::text) LIMIT 100)
    UNION
    (SELECT dialog_id FROM seed_dialog_roles WHERE role = 'background' ORDER BY md5(dialog_id::text) LIMIT 200)
) AS sample;
SQL
)"

# Самые новые 100 сообщений каждого диалога выборки; rn — номер от самого нового.
docker compose exec -T dialogs-coordinator sh -c 'psql -X -q -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB" -f -' <<SQL \
    | docker compose exec -T -e EXPECTED_COUNT="$expected_count" -e EXPECTED_SUM="$expected_sum" tarantool sh -c \
        'unset TT_INSTANCE_NAME TT_APP_NAME TT_CONFIG TT_WAL_MODE TT_MEMTX_MEMORY; exec tarantool /opt/tarantool/default/verify-messages.lua'
COPY (
    SELECT dialog_id, id, sender_id, recipient_id, text, round(extract(epoch FROM created_at) * 1000000)::bigint, rn
    FROM (
        SELECT *, row_number() OVER (PARTITION BY dialog_id ORDER BY id DESC) AS rn
        FROM dialog_messages
        WHERE dialog_id IN (${ids})
    ) AS ranked
    WHERE rn <= 100
) TO STDOUT;
SQL
