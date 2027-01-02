<?php

namespace Modules\Cargo\Services\Mobile;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{Cache, Crypt, Validator};
use Illuminate\Support\Str;
use Predis\Client;

final class LiveLocation
{
    public function __construct(private Realtime $gateway)
    {
    }

    private function execute(object $stop, string $op, string $device, string $actor, array $args): array
    {
        $socket = config('mobile_live.socket');
        $autoload = config('mobile_live.autoload');
        abort_unless($socket && is_readable($autoload) && is_writable($socket), 503, 'Live location unavailable.');
        require_once $autoload;
        $prefix = config('mobile_live.prefix', 'nwc:');
        $key = $prefix.'live:'.$stop->session_id;
        $deadline = Carbon::parse($stop->expires_at)->timestamp;
        try {
            $redis = new Client(['scheme' => 'unix', 'path' => $socket, 'timeout' => 1, 'read_write_timeout' => 1]);
            $result = $redis->eval(file_get_contents(__DIR__.'/live-location.lua'), 4,
                $key, $key.':point', $prefix.'device:'.$device, $prefix.'actor:'.$actor, $op, now()->timestamp, $deadline, ...$args);
        } catch (\Exception $e) {
            abort(503, 'Live location unavailable.');
        }
        if ($result[0] === 429) abort(429, 'Slow down.', ['Retry-After' => (string) max(1, $result[1] ?? 5)]);
        abort_unless($result[0] === 200, $result[0]);
        return $result;
    }

    // A missed signal is repaired by rewatching or renewing. Never retry a GPS write for fan-out.
    private function notify(callable $send): void
    {
        $key = 'mobile-live:gateway-unavailable';
        if (Cache::has($key)) return;
        try {
            $send();
        } catch (ConnectionException|\RuntimeException $e) {
            if (Cache::add($key, true, 5)) logger()->warning('Live location signal unavailable.');
        }
    }

    private function demand(object $stop): void
    {
        $this->notify(fn () => $this->gateway->prompt($stop, ['type' => 'location.demand'], 0.35));
    }

    public function viewer(object $stop, string $op, string $channel, string $audience, int $userId): array
    {
        $result = $this->execute($stop, $op, $channel, $audience.':'.$userId, [$channel, $audience]);
        if ($op === 'unwatch') {
            if (!$result[1]) $this->demand($stop);
            return ['watching' => false];
        }
        if ($op === 'watch' && !$result[3]) $this->demand($stop);
        $fix = $result[2] === '' ? null : json_decode(Crypt::decryptString($result[2]), true, 8, JSON_THROW_ON_ERROR);
        if ($fix && $fix['expiresAt'] <= now()->timestamp) $fix = null;
        if ($fix && isset($stop->grant_id) && ($class = DeliveryMatching::mapClass($stop->grant_id))) {
            $fix['vehicleClass'] = $class;
        }
        return ['watchUntil' => $result[1], 'position' => $fix, 'serverTime' => now()->timestamp];
    }

    public function operator(Request $request, object $stop, string $op): array
    {
        $rules = ['sessionId' => 'required|uuid'];
        if ($op !== 'start') $rules['liveId'] = 'required|uuid';
        if ($op !== 'end') $rules['foreground'] = 'required|accepted';
        if ($op === 'start') {
            $rules += ['consent' => 'required|accepted', 'audiences' => 'required|array|min:1|max:2',
                'audiences.*' => 'required|string|distinct|in:customer,dispatch'];
        }
        if ($op === 'update') {
            $rules += ['sequence' => 'required|integer|min:1|max:2147483647',
                'latitude' => 'required|numeric|between:-90,90', 'longitude' => 'required|numeric|between:-180,180',
                'accuracyMeters' => 'required|numeric|gt:0|max:100',
                'capturedAt' => 'required|integer|between:'.(now()->timestamp - 19).','.now()->timestamp];
        }
        $input = Validator::make($request->json()->all(), $rules)->validate();
        abort_unless($stop->session_id === $input['sessionId'], 410);
        $id = $input['liveId'] ?? (string) Str::uuid();
        $args = [$id];
        if ($op === 'start') {
            foreach (['customer', 'dispatch'] as $audience) {
                $args[] = (int) in_array($audience, $input['audiences'], true);
            }
        }
        if ($op === 'update') {
            $fix = [
                'latitude' => round($input['latitude'], 4), 'longitude' => round($input['longitude'], 4),
                'accuracyMeters' => (int) ceil($input['accuracyMeters']), 'capturedAt' => (int) $input['capturedAt'],
                'sequence' => (int) $input['sequence'],
                'expiresAt' => min(Carbon::parse($stop->expires_at)->timestamp, $input['capturedAt'] + 45),
            ];
            $args = [$id, $fix['sequence'], $fix['capturedAt'], Crypt::encryptString(json_encode($fix, JSON_THROW_ON_ERROR))];
        }
        $result = $this->execute($stop, $op, $stop->device_hash, 'grant:'.$stop->grant_id, $args);
        if ($op === 'start' && in_array('customer', $input['audiences'], true)) {
            $this->notify(fn () => $this->gateway->refreshOwner($stop->assignment_id));
        }
        if (($op === 'update' || $op === 'end') && $result[3]) {
            $this->notify(fn () => $this->gateway->publish($result[3], ['type' => 'location.changed'], 0.35));
        }
        if ($op === 'end') return ['sharing' => false];
        return ['liveId' => $id, 'expiresAt' => $result[1], 'demandUntil' => $result[2] ?? 0,
            'serverTime' => now()->timestamp];
    }
}
