-- Проверка сохранности подтверждённых записей при аварийной остановке Tarantool (bench/tarantool-durability.sh).
-- «worker»: клиент шлёт сообщения через UDF dialogs.send подряд от нескольких файберов (у каждого свой номер и своя
--   последовательность меток dur:<прогон>:<файбер>:<номер>) и считает подтверждённые; при первой ошибке соединения (сервер убит)
--   файбер останавливается. Итог — /data/acks-<прогон>.json: сколько подтвердили файберы.
-- «verify»: после перезапуска (под admin, из такого же клиентского контейнера) считает по меткам, сколько сообщений каждого файбера
--   сохранилось, и печатает «файбер подтверждено найдено потеряно».
local net_box = require('net.box')
local fiber = require('fiber')
local json = require('json')
local clock = require('clock')

local run = os.getenv('RUN')

if arg[1] == 'worker' then
    local clients = tonumber(os.getenv('CLIENTS'))
    local dialog = os.getenv('DIALOG')
    local acked = {}
    local finished = fiber.channel(clients)
    for number = 1, clients do
        acked[number] = 0
        fiber.create(function()
            local connection = net_box.connect(('%s:%s'):format(os.getenv('TARANTOOL_HOST'), os.getenv('TARANTOOL_PORT')), {
                user = os.getenv('TARANTOOL_USER'), password = os.getenv('TARANTOOL_PASSWORD'), wait_connected = 5,
            })
            local sequence = 0
            while true do
                sequence = sequence + 1
                local milliseconds = math.floor(clock.realtime() * 1000)
                local id = ('%08x-%04x-7%03x-8%03x-%012x'):format(math.floor(milliseconds / 65536), milliseconds % 65536,
                    number, sequence % 4096, math.random(0, 0xffffffffffff))
                local ok = pcall(connection.call, connection, 'dialogs.send', {
                    dialog, id, 'c0000000-0000-4000-8000-000000000001', 'c0000000-0000-4000-8000-000000000002',
                    ('dur:%s:%d:%d'):format(run, number, sequence), milliseconds * 1000,
                })
                if not ok then
                    break
                end
                acked[number] = sequence
            end
            finished:put(true)
        end)
    end
    for _ = 1, clients do
        finished:get()
    end
    local file = assert(io.open(('/data/acks-%s.json'):format(run), 'w'))
    file:write(json.encode(acked))
    file:close()
    os.exit(0)
end

-- verify
local file = assert(io.open(('/data/acks-%s.json'):format(run)))
local acked = json.decode(file:read('*a'))
file:close()
local conn = net_box.connect(('%s:%s'):format(os.getenv('TARANTOOL_HOST'), os.getenv('TARANTOOL_PORT')),
    {user = 'admin', password = os.getenv('TARANTOOL_ADMIN_PASSWORD'), wait_connected = 5})
local found = conn:eval([[
    local prefix = ...
    require('fiber').self():set_max_slice(120)
    local counts = {}
    for _, tuple in box.space.dialog_messages:pairs() do
        local text = tuple[5]
        if text:sub(1, #prefix) == prefix then
            local number = tonumber(text:match('^[^:]+:[^:]+:(%d+):'))
            counts[number] = (counts[number] or 0) + 1
        end
    end
    return counts
]], {('dur:%s:'):format(run)})
local confirmed, present, lost = 0, 0, 0
for number, count in pairs(acked) do
    local have = found[tonumber(number)] or found[number] or 0
    confirmed = confirmed + count
    present = present + have
    lost = lost + math.max(0, count - have)
end
print(('подтверждено %d, найдено %d, потеряно подтверждённых %d (найдено сверх подтверждённых %d: успели записаться, не успев ответить)'):format(
    confirmed, present, lost, math.max(0, present - confirmed)))
os.exit(0)
