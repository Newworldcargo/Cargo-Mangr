<?php

// Manual staging probe. Aggregate counts only. No account IDs, tickets or GPS payloads.
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Cargo\Services\Mobile\Realtime;

if (PHP_SAPI !== 'cli') exit(2);
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (!$app->environment('staging') || config('app.debug')
    || rtrim(config('app.url'), '/') !== 'https://staging.newworldcargo.com') {
    fwrite(STDERR, "STOP expected NWC staging\n");
    exit(2);
}

$status = 0;
$check = function (bool $ok, string $message) use (&$status): void {
    echo ($ok ? 'PASS ' : 'WARN ').$message.PHP_EOL;
    if (!$ok) $status = 1;
};
try {
    $check(app(Realtime::class)->enabled() && is_writable('/run/nwc-staging-publish.sock'),
        'Gateway configuration and publish socket permissions');
    foreach (['mobile_dispatch_events' => 'created_at', 'mobile_availability' => 'updated_at'] as $table => $column) {
        $summary = DB::table($table)->whereNull('relayed_at')
            ->selectRaw("COUNT(*) AS pending, MIN($column) AS oldest")->first();
        $age = $summary->oldest ? max(0, now()->timestamp - Carbon::parse($summary->oldest)->timestamp) : 0;
        $check($age <= 30, "$table pending=$summary->pending oldestSeconds=$age");
    }
} catch (Throwable $e) {
    $check(false, 'Cannot inspect relay or database');
}
try {
    if (!is_readable(config('mobile_live.autoload')) || !is_writable(config('mobile_live.socket'))) {
        throw new RuntimeException();
    }
    require_once config('mobile_live.autoload');
    $redis = new Predis\Client(['scheme' => 'unix', 'path' => config('mobile_live.socket'),
        'timeout' => 1, 'read_write_timeout' => 1]);
    $memory = $redis->info('memory')['Memory'];
    $max = (int) $memory['maxmemory'];
    $used = (int) $memory['used_memory'];
    $check($max > 0 && $used < $max * 0.7 && $memory['maxmemory_policy'] === 'noeviction',
        "Location Redis bytes=$used limit=$max policy=".$memory['maxmemory_policy']);
} catch (Throwable $e) {
    $check(false, 'Cannot inspect location Redis');
}
exit($status);
