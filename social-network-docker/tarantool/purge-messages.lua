-- Удаляет из Tarantool сообщения, текст которых начинается с PREFIX (метки замеров load:<время>-…). Запускается внутри контейнера
-- под admin (bench/dialog.sh и dialog-storage.sh). Остальные сообщения не трогаются. Печатает число удалённых.
-- COUNT_ONLY=1: ничего не удаляет, печатает число сообщений с таким префиксом.
-- Нужен для замеров: Tarantool хранит всё в памяти, а отправки на скорости десятков тысяч в секунду за прогон заполнили бы память.
local net_box = require('net.box')
local prefix = os.getenv('PREFIX')
if prefix == nil or #prefix < 6 then
    io.stderr:write('PREFIX обязателен и не короче 6 символов (иначе можно удалить чужие сообщения)\n')
    os.exit(1)
end

local conn = net_box.connect('127.0.0.1:3301', {user = 'admin', password = os.getenv('TARANTOOL_ADMIN_PASSWORD')})
local removed = conn:eval([[
    local prefix, count_only = ...
    local fiber = require('fiber')
    local space = box.space.dialog_messages
    local keys, scanned = {}, 0
    for _, tuple in space:pairs() do
        if tuple[5]:sub(1, #prefix) == prefix then
            keys[#keys + 1] = {tuple[1], tuple[2]}
        end
        scanned = scanned + 1
        if scanned % 20000 == 0 then
            fiber.yield()
        end
    end
    if count_only then
        return #keys
    end
    for index, key in ipairs(keys) do
        space:delete(key)
        if index % 2000 == 0 then
            fiber.yield()
        end
    end

    return #keys
]], {prefix, os.getenv('COUNT_ONLY') == '1'})
print(removed)
os.exit(0)
