-- Only opaque channel IDs, timing, sequence, and an encrypted latest fix enter Redis.
local state, point = KEYS[1], KEYS[2]
local op, now, deadline = ARGV[1], tonumber(ARGV[2]), tonumber(ARGV[3])
local ttl = math.min(75, deadline - now)
if ttl <= 0 then return {410} end

-- Rate budgets are independent of shipment actions. Never throttle withdrawal here.
if op ~= 'end' and op ~= 'unwatch' then
    for i = 3, 4 do
        local count = redis.call('INCR', KEYS[i])
        if count == 1 then redis.call('EXPIRE', KEYS[i], 60) end
        if count > (i == 3 and 36 or 72) then return {429, redis.call('TTL', KEYS[i])} end
    end
end

local id = redis.call('HGET', state, 'id')
if op == 'start' then
    if id then return {409} end
    redis.call('DEL', point)
    redis.call('HSET', state, 'id', ARGV[4], 'customer', ARGV[5], 'dispatch', ARGV[6])
    redis.call('EXPIRE', state, ttl)
    return {200, now + ttl}
end
if not id then return {410} end

local watchers, untilTime = {}, 0
local fields = redis.call('HGETALL', state)
for i = 1, #fields, 2 do
    local name = fields[i]
    if string.sub(name, 1, 4) == 'nwc.' then
        local expires = tonumber(fields[i+1])
        if expires <= now or (op == 'unwatch' and name == ARGV[4]) then
            redis.call('HDEL', state, name)
        else
            table.insert(watchers, name)
            untilTime = math.max(untilTime, expires)
        end
    end
end
if #watchers == 0 then redis.call('DEL', point) end
if op == 'watch' or op == 'snapshot' or op == 'unwatch' then
    local channel = ARGV[4]
    if redis.call('HGET', state, ARGV[5]) ~= '1' then return {404} end
    if op == 'unwatch' then return {200, untilTime} end
    local expires = tonumber(redis.call('HGET', state, channel))
    if op == 'watch' then
        if #watchers == 0 then redis.call('HSET', state, 'since', now) end
        if not expires and #watchers >= 12 then return {429} end
        expires = math.min(now + 45, deadline, now + redis.call('TTL', state))
        redis.call('HSET', state, channel, expires)
    elseif not expires then
        return {410}
    end
    return {200, expires, redis.call('GET', point) or '', #watchers}
end

if id ~= ARGV[4] then return {410} end
if op == 'end' then
    redis.call('DEL', state, point)
    return {200, 0, 0, watchers}
end
if op == 'update' then
    if #watchers == 0 then return {409} end
    local seq, captured = tonumber(ARGV[5]), tonumber(ARGV[6])
    if captured < tonumber(redis.call('HGET', state, 'since')) then return {422} end
    if seq <= tonumber(redis.call('HGET', state, 'seq') or '0')
        or captured <= tonumber(redis.call('HGET', state, 'captured') or '0') then return {409} end
    if now - tonumber(redis.call('HGET', state, 'received') or '0') < 5 then return {429} end
    redis.call('HSET', state, 'seq', seq, 'captured', captured, 'received', now)
    redis.call('SET', point, ARGV[7], 'EX', math.min(captured + 45, deadline) - now)
end
redis.call('EXPIRE', state, ttl)
return {200, now + ttl, untilTime, watchers}
