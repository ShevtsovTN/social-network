-- Проверка UDF и прав Tarantool (make tarantool-test): выполняется внутри контейнера, подключается по iproto
-- под пользователем приложения (execute только на dialogs.*) и под admin. Очищает space до и после — только для стенда без данных
-- (после засева диалогов не запускать: TRUNCATE удалит сообщения).
local net_box = require('net.box')
local uuid = require('uuid')
local fiber = require('fiber')
local function connect(user, password)
  return net_box.connect('127.0.0.1:3301', {user = user, password = password})
end
local admin = connect('admin', os.getenv('TARANTOOL_ADMIN_PASSWORD'))
local app = connect(os.getenv('TARANTOOL_USER'), os.getenv('TARANTOOL_PASSWORD'))
local function check(name, ok) print((ok and 'OK   ' or 'FAIL ') .. name) end
local function fails(fn, pattern)
  local ok, err = pcall(fn)
  return not ok and tostring(err):find(pattern, 1, true) ~= nil, tostring(err)
end
print('wal_mode', admin:eval('return box.cfg.wal_mode'), 'memtx_memory', admin:eval('return box.cfg.memtx_memory'))
admin:eval('box.space.dialog_messages:truncate()')

local A, B = uuid.new():str(), uuid.new():str()
local D = uuid.new():str()
local function id(n) return string.format('0193%04x-0000-7000-8000-%012x', n, n) end
for n = 1, 5 do
  app:call('dialogs.send', {D, id(n), n % 2 == 0 and A or B, n % 2 == 0 and B or A, 'msg ' .. n, 1700000000000000 + n})
end
local page = app:call('dialogs.list', {D, 50})
check('list returns 5 rows old->new', #page == 5 and page[1][4] == 'msg 1' and page[5][4] == 'msg 5')
check('row has uuid strings and integer micros', page[1][1] == id(1) and page[1][5] == 1700000000000001)
page = app:call('dialogs.list', {D, 2})
check('limit keeps newest two, old->new', #page == 2 and page[1][4] == 'msg 4' and page[2][4] == 'msg 5')
page = app:call('dialogs.list', {D, 2, id(4)})
check('before=id(4): msg2,msg3', #page == 2 and page[1][4] == 'msg 2' and page[2][4] == 'msg 3')
page = app:call('dialogs.list', {D, 10, id(1)})
check('before oldest is empty (does not cross into other dialog)', #page == 0)
-- другой диалог с меньшим dialog_id не должен подмешиваться
local D2 = '00000000-0000-4000-8000-000000000000'
app:call('dialogs.send', {D2, id(9), A, B, 'other', 1})
page = app:call('dialogs.list', {D, 10, id(1)})
check('lower dialog_id does not leak through cursor', #page == 0)
page = app:call('dialogs.list', {D, 10, box.NULL})
check('before=NULL same as no cursor', #page == 5)
check('unknown dialog empty', #app:call('dialogs.list', {uuid.new():str(), 5}) == 0)
local ok, err = fails(function() app:call('dialogs.send', {D, id(1), A, B, 'dup', 1}) end, 'Duplicate')
check('duplicate id rejected: ' .. err:sub(1, 60), ok)
check('self message rejected', (fails(function() app:call('dialogs.send', {D, id(20), A, A, 'x', 1}) end, 'differ')))
check('blank text rejected', (fails(function() app:call('dialogs.send', {D, id(21), A, B, '   ', 1}) end, 'blank')))
check('empty text rejected', (fails(function() app:call('dialogs.send', {D, id(22), A, B, '', 1}) end, 'blank')))
check('2001 chars rejected', (fails(function() app:call('dialogs.send', {D, id(23), A, B, string.rep('я', 2001), 1}) end, '2000')))
check('2000 chars ok', pcall(function() app:call('dialogs.send', {D, id(24), A, B, string.rep('я', 2000), 1}) end))
check('newline-only text allowed (как btrim)', pcall(function() app:call('dialogs.send', {D, id(25), A, B, '\n', 1}) end))
check('bad uuid rejected', (fails(function() app:call('dialogs.send', {'nope', id(26), A, B, 'x', 1}) end, 'UUID')))
check('limit 0 rejected', (fails(function() app:call('dialogs.list', {D, 0}) end, 'limit')))
check('negative created_at rejected', (fails(function() app:call('dialogs.send', {D, id(27), A, B, 'x', -1}) end, 'created_at')))
-- права
check('space is invisible to the app user', app.space.dialog_messages == nil)
check('app cannot eval', (fails(function() app:eval('return 1') end, 'access')))
check('app cannot insert directly', (fails(function() app:call('box.space.dialog_messages:insert', {{}}) end, 'access')))
local guest = net_box.connect('127.0.0.1:3301')
check('guest cannot call UDF', (fails(function() guest:call('dialogs.list', {D, 1}) end, 'access')))
-- кириллица и эмодзи
app:call('dialogs.send', {D, id(30), A, B, 'Эмодзи 🙂 漢字', 1})
page = app:call('dialogs.list', {D, 1})
check('unicode round trip', page[1][4] == 'Эмодзи 🙂 漢字')
admin:eval('box.space.dialog_messages:truncate()')
os.exit(0)
