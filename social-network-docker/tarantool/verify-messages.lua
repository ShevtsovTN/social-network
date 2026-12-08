-- Сверка Tarantool с Citus (make verify-dialogs-tarantool). Запускается внутри контейнера под admin.
-- 1. Число сообщений и контрольная сумма всех строк (EXPECTED_COUNT и EXPECTED_SUM из Citus): для строки
--    «dialog|id|sender|recipient|text|микросекунды» берутся первые 8 hex-символов md5 как число, числа складываются.
-- 2. Страницы диалогов через UDF dialogs.list (как их читает приложение): stdin — строки «dialog, id, sender, recipient, text,
--    микросекунды, номер от самого нового» самых новых 100 сообщений выборки диалогов из Citus. Первая страница (50 новых) и
--    вторая (курсор before — самый старый id первой) должны совпасть до поля.
local net_box = require('net.box')
local conn = net_box.connect('127.0.0.1:3301', {user = 'admin', password = os.getenv('TARANTOOL_ADMIN_PASSWORD')})

local failures = 0
local function fail(message)
    failures = failures + 1
    io.stderr:write('РАСХОЖДЕНИЕ: ' .. message .. '\n')
end

local count, sum = conn:eval([[
    local digest = require('digest')
    -- Обход всех строк без передачи управления дольше слайса файбера (1 с) обрывается: на время сверки лимит снимается.
    require('fiber').self():set_max_slice(300)
    local count, sum = 0, 0
    for _, tuple in box.space.dialog_messages:pairs() do
        local line = table.concat({tostring(tuple[1]), tostring(tuple[2]), tostring(tuple[3]), tostring(tuple[4]), tuple[5],
            string.format('%.0f', tonumber(tuple[6]))}, '|')
        sum = sum + tonumber(digest.md5_hex(line):sub(1, 8), 16)
        count = count + 1
    end
    return count, string.format('%.0f', sum)
]])
print(('Tarantool: %d сообщений, контрольная сумма %s'):format(count, sum))
print(('Citus:     %s сообщений, контрольная сумма %s'):format(os.getenv('EXPECTED_COUNT'), os.getenv('EXPECTED_SUM')))
if tostring(count) ~= os.getenv('EXPECTED_COUNT') then fail('число сообщений') end
if sum ~= os.getenv('EXPECTED_SUM') then fail('контрольная сумма') end

local escapes = {n = '\n', t = '\t', r = '\r', b = '\b', f = '\f', v = '\v', ['\\'] = '\\'}
local function unescape(text)
    return (text:gsub('\\(.)', function(character) return escapes[character] or ('\\' .. character) end))
end

local dialogs, order = {}, {}
for line in io.stdin:lines() do
    local dialog, id, sender, recipient, text, micros, rank = line:match('^([^\t]*)\t([^\t]*)\t([^\t]*)\t([^\t]*)\t([^\t]*)\t([^\t]*)\t([^\t]*)$')
    if dialog == nil then
        fail('не разобрана строка выборки: ' .. line:sub(1, 100))
    else
        if dialogs[dialog] == nil then
            dialogs[dialog] = {}
            order[#order + 1] = dialog
        end
        local rows = dialogs[dialog]
        rows[#rows + 1] = {id, sender, recipient, unescape(text), tonumber(micros), tonumber(rank)}
    end
end

local function same(expected, actual, label)
    -- expected: строки от самого нового (rank), actual: страница от старых к новым.
    if #expected ~= #actual then
        fail(('%s: ожидалось %d сообщений, получено %d'):format(label, #expected, #actual))
        return
    end
    for index, row in ipairs(expected) do
        local got = actual[#actual - index + 1]
        if got[1] ~= row[1] or got[2] ~= row[2] or got[3] ~= row[3] or got[4] ~= row[4] or tonumber(got[5]) ~= row[5] then
            fail(('%s: строка %d (id %s) отличается'):format(label, index, row[1]))
            return
        end
    end
end

local pages, messages = 0, 0
for _, dialog in ipairs(order) do
    local rows = dialogs[dialog]
    table.sort(rows, function(left, right) return left[6] < right[6] end)
    local first, second = {}, {}
    for _, row in ipairs(rows) do
        if row[6] <= 50 then first[#first + 1] = row else second[#second + 1] = row end
    end

    local page = conn:call('dialogs.list', {dialog, 50})
    same(first, page, 'диалог ' .. dialog .. ', первая страница')
    pages = pages + 1
    messages = messages + #page
    if #page > 0 then
        local next_page = conn:call('dialogs.list', {dialog, 50, page[1][1]})
        same(second, next_page, 'диалог ' .. dialog .. ', страница по курсору')
        pages = pages + 1
        messages = messages + #next_page
    end
end
print(('Диалогов в выборке: %d, страниц сверено: %d, сообщений на них: %d'):format(#order, pages, messages))

if failures > 0 then
    io.stderr:write(('Сверка не пройдена: %d расхождений\n'):format(failures))
    os.exit(1)
end
print('Сверка пройдена')
os.exit(0)
