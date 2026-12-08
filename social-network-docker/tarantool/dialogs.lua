-- UDF диалогов (ДЗ «Применение In-Memory СУБД»). Приложения вызывают только dialogs.send и dialogs.list через call:
-- прямых select/insert в space из PHP нет, у пользователя приложения право execute на эти функции и больше ничего.
-- Доменная логика (идентификатор диалога, value objects, проверка получателя, UUIDv7) остаётся в PHP; здесь логика хранения:
-- проверки данных (дублируют CHECK из SQL-схемы db/dialogs/migrations), вставка с отказом на повторный id, страница диалога.

local ffi = require('ffi')
local uuid = require('uuid')
local utf8 = require('utf8')

local MAX_TEXT_LENGTH = 2000
-- Страница больше этого размера не нужна ни одному клиенту: защита от случайного обхода всего диалога.
local MAX_PAGE_SIZE = 1000

-- Схема. Идентификаторы хранятся как uuid (16 байт): порядок uuid в индексе совпадает с порядком строк UUIDv7,
-- то есть с хронологией (проверено опытом на 200 000 случайных значений, см. отчёт), поэтому id служит и курсором.
-- created_at — микросекунды от эпохи Unix (UTC): точность та же, что у timestamptz в PostgreSQL.
local space = box.schema.space.create('dialog_messages', {
    if_not_exists = true,
    format = {
        {name = 'dialog_id', type = 'uuid'},
        {name = 'id', type = 'uuid'},
        {name = 'sender_id', type = 'uuid'},
        {name = 'recipient_id', type = 'uuid'},
        {name = 'text', type = 'string'},
        {name = 'created_at', type = 'unsigned'},
    },
})
-- Единственный индекс, как первичный ключ (dialog_id, id) в Citus: обслуживает и страницу диалога, и её сортировку.
space:create_index('primary', {
    if_not_exists = true,
    type = 'TREE',
    unique = true,
    parts = {{field = 'dialog_id', type = 'uuid'}, {field = 'id', type = 'uuid'}},
})

-- Tarantool работает на LuaJIT (Lua 5.1): нет math.type и оператора //. Малые целые приходят как number, а большие
-- (микросекунды от эпохи не помещаются в 32 бита) msgpack отдаёт как cdata uint64_t/int64_t.
local function is_integer(value)
    if type(value) == 'cdata' then
        return ffi.istype('uint64_t', value) or ffi.istype('int64_t', value)
    end

    return type(value) == 'number' and value == math.floor(value)
end

local function illegal(message)
    box.error(box.error.ILLEGAL_PARAMS, message)
end

local function parse_uuid(value, name)
    local parsed = type(value) == 'string' and uuid.fromstr(value) or nil
    if parsed == nil then
        illegal(name .. ' must be a UUID')
    end

    return parsed
end

local dialogs = {}

-- Сохраняет сообщение. Повторный id в том же диалоге — ошибка (Duplicate key exists), как нарушение первичного ключа.
function dialogs.send(dialog_id, id, sender_id, recipient_id, text, created_at)
    local sender = parse_uuid(sender_id, 'sender_id')
    local recipient = parse_uuid(recipient_id, 'recipient_id')
    if sender == recipient then
        illegal('sender_id must differ from recipient_id')
    end
    -- btrim(text) <> '' в SQL убирает только пробелы, поэтому и здесь «пустой» текст — только из пробелов.
    if type(text) ~= 'string' or text:find('[^ ]') == nil then
        illegal('text must not be blank')
    end
    if utf8.len(text) == nil or utf8.len(text) > MAX_TEXT_LENGTH then
        illegal('text must be valid UTF-8 up to ' .. MAX_TEXT_LENGTH .. ' characters')
    end
    if not is_integer(created_at) or created_at < 0 then
        illegal('created_at must be a non-negative integer (microseconds)')
    end

    space:insert({parse_uuid(dialog_id, 'dialog_id'), parse_uuid(id, 'id'), sender, recipient, text, created_at})
end

-- Страница диалога: не больше limit самых новых сообщений, а при заданном before — самых новых среди тех, чей id меньше него.
-- Порядок внутри страницы от старых к новым. Строка: {id, sender_id, recipient_id, text, created_at}.
function dialogs.list(dialog_id, limit, before)
    local dialog = parse_uuid(dialog_id, 'dialog_id')
    if not is_integer(limit) or limit < 1 or limit > MAX_PAGE_SIZE then
        illegal('limit must be an integer from 1 to ' .. MAX_PAGE_SIZE)
    end

    local key, iterator
    if before == nil or before == box.NULL then
        -- Обратный обход всех сообщений диалога (по префиксу ключа).
        key, iterator = {dialog}, 'REQ'
    else
        -- Строго меньше курсора; сообщение-курсор существовать не обязано. Обход может выйти за пределы диалога
        -- (к предыдущему dialog_id), поэтому ниже проверяется принадлежность.
        key, iterator = {dialog, parse_uuid(before, 'before')}, 'LT'
    end

    local rows = {}
    for _, tuple in space.index.primary:pairs(key, {iterator = iterator}) do
        if tuple[1] ~= dialog then
            break
        end
        rows[#rows + 1] = {tostring(tuple[2]), tostring(tuple[3]), tostring(tuple[4]), tuple[5], tuple[6]}
        if #rows == limit then
            break
        end
    end

    -- Выбраны самые новые, а страница отдаётся от старых к новым.
    local count = #rows
    for index = 1, math.floor(count / 2) do
        rows[index], rows[count - index + 1] = rows[count - index + 1], rows[index]
    end

    return rows
end

-- Функции регистрируются как объекты схемы, чтобы на них можно было выдать право execute. setuid: тело выполняется
-- с правами владельца функции (admin, под ним выполняется этот файл), а не вызывающего, поэтому пользователю приложения
-- не нужен доступ к space. Без setuid вставка из UDF падала бы с «Write access to space is denied».
rawset(_G, 'dialogs', dialogs)
for _, name in ipairs({'dialogs.send', 'dialogs.list'}) do
    box.schema.func.create(name, {if_not_exists = true, language = 'LUA', setuid = true})
end

-- Пользователи. Пароли только из окружения контейнера, в файлы они не попадают.
local function required_env(name)
    local value = os.getenv(name)
    if value == nil or value == '' then
        error(name .. ' must be set')
    end

    return value
end

local function ensure_user(name, password)
    box.schema.user.create(name, {if_not_exists = true, password = password})
    -- Пароль сверяется при каждом старте: смена переменной окружения вступает в силу после перезапуска.
    box.schema.user.passwd(name, password)
end

local app_user = os.getenv('TARANTOOL_USER') or 'dialogs_app'
ensure_user(app_user, required_env('TARANTOOL_PASSWORD'))
for _, name in ipairs({'dialogs.send', 'dialogs.list'}) do
    box.schema.user.grant(app_user, 'execute', 'function', name, {if_not_exists = true})
end

-- admin нужен только для замеров, сида и тестов (evaluate, очистка); приложения под ним не работают.
box.schema.user.passwd('admin', required_env('TARANTOOL_ADMIN_PASSWORD'))
