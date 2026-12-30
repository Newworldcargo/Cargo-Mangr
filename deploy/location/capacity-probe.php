<?php

// This probe always starts its own disposable, Unix-only Redis in a private directory.
declare(strict_types=1);

$lib = getenv('NWC_LOCATION_LIB') ?: '/usr/local/lib/nwc-staging/location';
require $lib.'/Predis/autoload.php';
$script = file_get_contents(__DIR__.'/../../Modules/Cargo/Services/Mobile/live-location.lua');
$dir = sys_get_temp_dir().'/nwc-probe-'.bin2hex(random_bytes(10));
if (!mkdir($dir, 0700)) exit(1);
$socket = $dir.'/redis.sock';
$process = proc_open([$lib.'/redis-server', '--port', '0', '--unixsocket', $socket, '--unixsocketperm', '700',
    '--save', '', '--appendonly', 'no', '--maxmemory', '8mb', '--maxmemory-policy', 'noeviction',
    '--slowlog-log-slower-than', '-1', '--loglevel', 'warning'],
    [['file','/dev/null','r'], ['file','/dev/null','w'], ['file','/dev/null','w']],
    $pipes, $dir, ['LD_LIBRARY_PATH' => $lib]);
if (!is_resource($process)) throw new RuntimeException('Cannot start disposable store');
try {
    for ($i = 0; $i < 100 && !file_exists($socket); ++$i) usleep(20000);
    $redis = new Predis\Client(['scheme' => 'unix', 'path' => $socket, 'read_write_timeout' => 2]);
    $memory = function () use ($redis): int {
        $info = $redis->info('memory');
        return (int) $info['Memory']['used_memory'];
    };
    $call = function (int $i, string $op, array $args) use ($redis, $script): array {
        $sender = in_array($op, ['start', 'update', 'end'], true);
        $device = hash('sha256', ($sender ? 'sender' : 'viewer').$i);
        $key = 'probe:live:'.str_pad((string) $i, 36, '0', STR_PAD_LEFT);
        return $redis->eval($script, 4, $key, $key.':point', 'device:'.$device,
            'actor:'.($sender ? 'grant:' : 'customer:').$i, $op, time(), time()+1800, ...$args);
    };
    $check = function (bool $ok, string $reason): void {
        if (!$ok) throw new RuntimeException($reason);
    };
    $warm = $memory();
    $payload = str_repeat('x', 512);
    $started = time();
    $samples = [];
    for ($i = 1; $i <= 500; ++$i) {
        $channel = 'nwc.'.hash('sha256', 'viewer'.$i);
        $id = str_pad((string) $i, 36, '0', STR_PAD_LEFT);
        $check($call($i, 'start', [$id, 1, 0])[0] === 200, 'Start failed');
        $check($call($i, 'watch', [$channel, 'customer'])[0] === 200, 'Watch failed');
        $check($call($i, 'update', [$id, 1, time(), $payload])[0] === 200, 'Update failed');
        $check($call($i, 'snapshot', [$channel, 'customer'])[2] === $payload, 'Snapshot failed');
        if (in_array($i, [1, 10, 50, 100, 500])) $samples[$i] = $memory();
    }
    $check(time() - $started < 40, 'First points may be expiring. Discard sample.');
    // Force memory pressure only on the process created above.
    $redis->config('SET', 'maxmemory', 1);
    $denied = false;
    try {
        $call(501, 'start', ['new', 1, 0]);
    } catch (Predis\Response\ServerException $e) {
        $denied = str_contains($e->getMessage(), 'OOM');
    }
    $check($denied, 'Expected writes to fail under memory pressure');
    $check($call(500, 'end', [$id])[0] === 200, 'Could not stop sharing under pressure');
    $redis->config('SET', 'maxmemory', 8388608);
    $check($call(500, 'watch', [$channel, 'customer'])[0] === 410, 'Ended position still available');
    $check($call(501, 'start', ['new', 1, 0])[0] === 200, 'Recovery failed');
    echo json_encode(['baselineBytes' => $warm, 'usedBytesBySessionCount' => $samples,
        'memoryPressure' => 'new writes denied, withdrawal and recovery passed'], JSON_PRETTY_PRINT), PHP_EOL;
} finally {
    proc_terminate($process);
    proc_close($process);
    if (file_exists($socket)) unlink($socket);
    rmdir($dir);
}
