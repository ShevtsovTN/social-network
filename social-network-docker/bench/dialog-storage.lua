-- Нагрузка на UDF Tarantool в обход PHP (ДЗ «Применение In-Memory СУБД»): аналог pgbench из dialog-storage.sh для Citus.
-- Каждый «клиент» — файбер со своим соединением, один запрос за раз (как клиент pgbench): send вызывает dialogs.send,
-- list — dialogs.list(dialog, 50). Пара «диалог, отправитель, получатель» выбирается из /data/pick.tsv тем же способом, что в
-- Citus (10% горячий диалог, 20% «Леди Гага», 70% фон), вызовы идут под пользователем приложения, как из PHP.
-- Режимы: «worker <номер>» — один процесс, пишет итог в /data/out-<операция>-<клиенты>-<номер>.json (процессов несколько:
-- один процесс Lua сам может упереться в CPU раньше сервера); «merge» — складывает итоги процессов и печатает одну строку:
-- tps avg_ms p50_ms p95_ms p99_ms max_ms ошибок.
-- Окружение: OPERATION (send|list), CLIENTS, PROCS, WARMUP и DURATION (секунды), START (unix-время старта, общее для процессов),
-- MARKER (текст отправляемых сообщений), TARANTOOL_HOST, TARANTOOL_PORT, TARANTOOL_USER, TARANTOOL_PASSWORD.
local net_box = require('net.box')
local fiber = require('fiber')
local clock = require('clock')
local json = require('json')

local operation = os.getenv('OPERATION')
local clients = tonumber(os.getenv('CLIENTS'))
local procs = tonumber(os.getenv('PROCS')) or 1
local warmup = tonumber(os.getenv('WARMUP')) or 10
local duration = tonumber(os.getenv('DURATION')) or 30
local BUCKET_SECONDS = 1e-5 -- гистограмма задержек: 10 мкс
local BUCKETS = 10000       -- до 100 мс, дальше последняя корзина

local function out_path(index)
    return ('/data/out-%s-%d-%d.json'):format(operation, clients, index)
end

if arg[1] == 'merge' then
    local ops, errors, sum, max = 0, 0, 0, 0
    local hist = {}
    for index = 1, procs do
        local file = io.open(out_path(index))
        if file ~= nil then
            local part = json.decode(file:read('*a'))
            file:close()
            ops, errors, sum = ops + part.ops, errors + part.errors, sum + part.sum
            max = math.max(max, part.max)
            for bucket, count in pairs(part.hist) do
                hist[tonumber(bucket)] = (hist[tonumber(bucket)] or 0) + count
            end
        end
    end
    local function percentile(share)
        local target, seen = ops * share, 0
        for bucket = 0, BUCKETS do
            seen = seen + (hist[bucket] or 0)
            if seen >= target then
                return bucket == BUCKETS and max or (bucket + 0.5) * BUCKET_SECONDS
            end
        end
        return max
    end
    print(('%.1f %.3f %.3f %.3f %.3f %.3f %d'):format(ops / duration, sum / ops * 1000, percentile(0.5) * 1000,
        percentile(0.95) * 1000, percentile(0.99) * 1000, max * 1000, errors))
    os.exit(0)
end

local index = tonumber(arg[2])
local share = math.floor(clients / procs) + ((index <= clients % procs) and 1 or 0)
local start = tonumber(os.getenv('START'))
local measure_from, stop = start + warmup, start + warmup + duration
local marker = os.getenv('MARKER')

local picks = {}
for line in io.lines('/data/pick.tsv') do
    local dialog, user, companion = line:match('^([^\t]+)\t([^\t]+)\t([^\t]+)$')
    picks[#picks + 1] = {dialog, user, companion}
end
math.randomseed(os.time() * 1000 + index)

local function message_id()
    -- UUIDv7-подобный: 48 бит времени в мс, затем случайные биты (порядок id совпадает с хронологией, как у приложения).
    local milliseconds = math.floor(clock.realtime() * 1000)
    return ('%08x-%04x-7%03x-8%03x-%012x'):format(math.floor(milliseconds / 65536), milliseconds % 65536, math.random(0, 0xfff),
        math.random(0, 0xfff), math.random(0, 0xffffffffffff))
end

local ops, errors, sum, max = 0, 0, 0, 0
local first_failure
local hist = {}
local finished = fiber.channel(share)

local function client()
    local connection = net_box.connect(('%s:%s'):format(os.getenv('TARANTOOL_HOST'), os.getenv('TARANTOOL_PORT')), {
        user = os.getenv('TARANTOOL_USER'),
        password = os.getenv('TARANTOOL_PASSWORD'),
        wait_connected = 5,
    })
    while clock.realtime() < start do
        fiber.sleep(0.01)
    end
    while true do
        local began = clock.realtime()
        if began >= stop then
            break
        end
        local pick = picks[math.random(#picks)]
        local ok, failure
        if operation == 'send' then
            ok, failure = pcall(connection.call, connection, 'dialogs.send',
                {pick[1], message_id(), pick[2], pick[3], marker, math.floor(began * 1e6)})
        else
            ok, failure = pcall(connection.call, connection, 'dialogs.list', {pick[1], 50})
        end
        local ended = clock.realtime()
        if began >= measure_from then
            if ok then
                local latency = ended - began
                ops, sum = ops + 1, sum + latency
                max = math.max(max, latency)
                local bucket = math.min(math.floor(latency / BUCKET_SECONDS), BUCKETS)
                hist[bucket] = (hist[bucket] or 0) + 1
            else
                errors = errors + 1
                first_failure = first_failure or tostring(failure)
            end
        end
    end
    connection:close()
    finished:put(true)
end

for _ = 1, share do
    fiber.create(client)
end
for _ = 1, share do
    finished:get()
end

if first_failure ~= nil then
    io.stderr:write(('Процесс %d: %d ошибок, первая: %s\n'):format(index, errors, first_failure))
end
local file = assert(io.open(out_path(index), 'w'))
local sparse = {}
for bucket, count in pairs(hist) do
    sparse[tostring(bucket)] = count
end
file:write(json.encode({ops = ops, errors = errors, sum = sum, max = max, hist = sparse}))
file:close()
os.exit(0)
