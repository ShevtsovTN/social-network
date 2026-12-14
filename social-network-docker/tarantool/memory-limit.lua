-- Что происходит, когда memtx_memory кончилась (bench/tarantool-memory.sh, одноразовый экземпляр с малой памятью).
-- Запускается внутри его контейнера. Под пользователем приложения шлёт сообщения до первой ошибки, затем проверяет, что
-- экземпляр жив, чтение работает, а после удаления части данных запись возобновляется.
local net_box = require('net.box')

local app = net_box.connect('127.0.0.1:3301', {user = os.getenv('TARANTOOL_USER'), password = os.getenv('TARANTOOL_PASSWORD')})
local admin = net_box.connect('127.0.0.1:3301', {user = 'admin', password = os.getenv('TARANTOOL_ADMIN_PASSWORD')})
local dialog = 'a0000000-0000-4000-8000-000000000001'
local sender, recipient = 'c0000000-0000-4000-8000-000000000001', 'c0000000-0000-4000-8000-000000000002'
local text = ('я'):rep(50) -- 100 байт

local function send(number)
    return pcall(app.call, app, 'dialogs.send', {dialog, ('01930000-%04x-7000-8000-%012x'):format(math.floor(number / 0x1000000000000), number % 0x1000000000000), sender, recipient, text, number})
end

print('memtx_memory:', admin:eval('return box.cfg.memtx_memory'))
local sent = 0
while true do
    local ok, err = send(sent + 1)
    if not ok then
        print(('первая ошибка после %d сообщений: %s'):format(sent, tostring(err):sub(1, 160)))
        break
    end
    sent = sent + 1
end
local slab = admin:eval('return box.slab.info()')
print(('использовано квоты: %s, арена: %s'):format(slab.quota_used_ratio, slab.arena_used_ratio))
print('статус экземпляра:', admin:eval('return box.info.status'))
print('чтение работает, страница из сообщений:', #app:call('dialogs.list', {dialog, 50}))
local failed = 0
for number = sent + 1, sent + 100 do
    if not send(number) then failed = failed + 1 end
end
print(('ещё 100 попыток записи: ошибок %d'):format(failed))
local removed = admin:eval([[
    local count = 0
    for _, tuple in box.space.dialog_messages.index.primary:pairs() do
        if count >= 1000 then break end
        box.space.dialog_messages:delete({tuple[1], tuple[2]})
        count = count + 1
    end
    return count
]])
local function try_to_write(label)
    local resumed, first_error = 0, nil
    for number = sent + 1000, sent + 1100 do
        local ok, err = send(number)
        if ok then resumed = resumed + 1 else first_error = first_error or tostring(err):sub(1, 100) end
    end
    print(('%s: записей прошло %d из 100%s'):format(label, resumed, first_error and (', ошибка: ' .. first_error) or ''))
end
try_to_write(('после удаления %d сообщений'):format(removed))
-- Память освобождается не сразу: пробуем снимок, затем удаляем много (около 20% данных).
admin:eval('box.snapshot()')
try_to_write('после снимка')
local removed_more = admin:eval([[
    local count, limit = 0, 50000
    local keys = {}
    for _, tuple in box.space.dialog_messages.index.primary:pairs() do
        keys[#keys + 1] = {tuple[1], tuple[2]}
        if #keys >= limit then break end
    end
    for _, key in ipairs(keys) do box.space.dialog_messages:delete(key) end
    return #keys
]])
try_to_write(('после удаления ещё %d сообщений'):format(removed_more))
local slab = admin:eval('return box.slab.info()')
print(('использовано квоты: %s, арена: %s, items_used_ratio: %s'):format(slab.quota_used_ratio, slab.arena_used_ratio, slab.items_used_ratio))
os.exit(0)
