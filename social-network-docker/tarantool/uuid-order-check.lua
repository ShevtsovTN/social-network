-- Порядок типа uuid в индексе Tarantool совпадает с порядком строк UUID (а значит, UUIDv7 — с хронологией)?
-- Запуск: docker run --rm -v $PWD/social-network-docker/tarantool/uuid-order-check.lua:/t.lua:ro tarantool/tarantool:3.9.0 tarantool /t.lua
-- Результат в отчёте docs/homework-inmemory/README.md (раздел 3).
local uuid = require('uuid')
box.cfg{}
local s = box.schema.space.create('t')
s:create_index('u', {parts = {{1, 'uuid'}}})
s:create_index('s', {parts = {{2, 'string'}}})
math.randomseed(42)
local function hex(n) local t = {} for i = 1, n do t[i] = string.format('%x', math.random(0, 15)) end return table.concat(t) end
for i = 1, 200000 do
  local id = hex(8) .. '-' .. hex(4) .. '-7' .. hex(3) .. '-8' .. hex(3) .. '-' .. hex(12)
  pcall(s.insert, s, {uuid.fromstr(id), id})
end
local a, b = {}, {}
for _, t in s.index.u:pairs() do a[#a + 1] = t[2] end
for _, t in s.index.s:pairs() do b[#b + 1] = t[2] end
local same = #a == #b
for i = 1, #a do if a[i] ~= b[i] then same = false break end end
print('rows', #a, 'uuid order == string order:', same)
os.exit(0)
