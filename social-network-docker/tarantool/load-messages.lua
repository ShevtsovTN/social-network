-- Загрузка сообщений в Tarantool из текста COPY (stdin) кластера Citus (make seed-dialogs-tarantool). Запускается внутри
-- контейнера и подключается по iproto под admin: вставка идёт прямо в space пакетами в одной транзакции, в обход UDF
-- (одноразовая копия, а не работа приложения). Строка stdin: dialog_id, id, sender_id, recipient_id, text, created_at
-- (микросекунды от эпохи), через табуляцию; текст экранирован форматом COPY (\n, \t, \\).
-- Параметры окружения: BATCH (строк в пакете, 2000), REPLACE=1 (очистить space перед загрузкой; без него непустой space — ошибка).
local net_box = require('net.box')
local clock = require('clock')

local batch_size = tonumber(os.getenv('BATCH')) or 2000
local conn = net_box.connect('127.0.0.1:3301', {user = 'admin', password = os.getenv('TARANTOOL_ADMIN_PASSWORD')})

local existing = conn:eval('return box.space.dialog_messages:count()')
if existing > 0 then
    if os.getenv('REPLACE') ~= '1' then
        io.stderr:write(('В space уже %d сообщений. Заменить: REPLACE=1 make seed-dialogs-tarantool\n'):format(existing))
        os.exit(1)
    end
    conn:eval('box.space.dialog_messages:truncate()')
end

local INSERT = [[
    local rows = ...
    local uuid = require('uuid')
    local space = box.space.dialog_messages
    box.begin()
    for _, row in ipairs(rows) do
        space:insert({uuid.fromstr(row[1]), uuid.fromstr(row[2]), uuid.fromstr(row[3]), uuid.fromstr(row[4]), row[5], row[6]})
    end
    box.commit()
]]

local escapes = {n = '\n', t = '\t', r = '\r', b = '\b', f = '\f', v = '\v', ['\\'] = '\\'}
local function unescape(text)
    if not text:find('\\', 1, true) then
        return text
    end

    return (text:gsub('\\(.)', function(character) return escapes[character] or ('\\' .. character) end))
end

local started = clock.monotonic()
local total, rows = 0, {}
local function flush()
    if #rows > 0 then
        conn:eval(INSERT, {rows})
        total = total + #rows
        rows = {}
        if total % 100000 < batch_size then
            io.stderr:write(('  %d строк, %.0f с\n'):format(total, clock.monotonic() - started))
        end
    end
end

for line in io.stdin:lines() do
    local dialog, id, sender, recipient, text, micros = line:match('^([^\t]*)\t([^\t]*)\t([^\t]*)\t([^\t]*)\t([^\t]*)\t([^\t]*)$')
    if dialog == nil then
        io.stderr:write('Не разобрана строка: ' .. line:sub(1, 200) .. '\n')
        os.exit(1)
    end
    rows[#rows + 1] = {dialog, id, sender, recipient, unescape(text), tonumber(micros)}
    if #rows >= batch_size then
        flush()
    end
end
flush()

print(('Загружено %d сообщений за %.1f с'):format(total, clock.monotonic() - started))
os.exit(0)
