<?php

namespace Modules\Cargo\Services\Mobile;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{Cache, Crypt, DB, Validator};
use Illuminate\Support\Str;
use Modules\Cargo\Entities\{Client, Shipment};
use Modules\Cargo\Services\ShipmentDispatchService;
use Modules\Users\Services\ImpersonationService;

final class LocationExchange
{
    private const WINDOW = 45;
    private const FRESH = 20;

    public function __construct(private Realtime $gateway, private ServiceStop $stops)
    {
    }

    private function job(Request $request, int $id): object
    {
        abort_unless($this->gateway->enabled(), 503);
        abort_unless($request->isJson() && !$request->query(), 415);
        $job = DB::table('mobile_assignments')->whereNotNull('active_shipment')
            ->whereNotIn('id', DB::table('mobile_delivery_incidents')->whereNotNull('open_assignment')->select('open_assignment'))
            ->whereIn('state', ['assigned', 'in_transit'])->find($id);
        abort_unless($job, 404);
        return $job;
    }

    private function active(object $job, ?Operator $operator = null): object
    {
        $role = $job->state === 'assigned' || Dispatch::direct($job) ? 'agent' : 'driver';
        $grant = $job->{$role.'_grant'};
        if (!$operator) {
            $event = DB::table('mobile_access_events')->find($grant);
            abort_unless($event, 404);
            $operator = Operator::current($event->user_id, $role);
        }
        abort_unless($operator->grant->app === $role && $operator->grant->id == $grant, 403);
        return $this->stops->forJob($operator, $job);
    }

    public function view(Request $request, int $id, string $operation, ?Client $client): array
    {
        $job = $this->job($request, $id);
        if ($client) {
            abort_unless($client->id == $job->client_id && $client->user_id == $job->customer_id, 404);
        } else {
            abort_if(app(ImpersonationService::class)->isActive(), 403);
            abort_unless(app(ShipmentDispatchService::class)->canManage($request->user(),
                Shipment::findOrFail($job->active_shipment)), 403);
        }
        $stop = $this->active($job);
        $channel = $this->gateway->viewer($request, !$client);
        if ($operation === 'ticket') return $this->gateway->connection($channel);

        if (in_array($operation, ['watch', 'snapshot', 'unwatch'], true)) {
            return app(LiveLocation::class)->viewer($stop, $operation, $channel,
                $client ? 'customer' : 'dispatch', $client ? $client->user_id : $request->user()->id);
        }

        $binding = ['channel' => $channel, 'assignmentId' => $id, 'revision' => (int) $job->revision,
            'session' => $stop->session_id];
        if ($operation === 'read') {
            $input = Validator::make($request->json()->all(), ['envelope' => 'required|string|max:4096'])->validate();
            try {
                $message = json_decode(Crypt::decryptString($input['envelope']), true);
            } catch (DecryptException $e) {
                abort(404);
            }
            abort_unless(($message['locationBinding'] ?? null) === $binding, 404);
            $pending = 'location:pending:'.$message['requestId'];
            abort_unless(Cache::has($pending) && $message['expiresAt'] > now()->timestamp &&
                Cache::add('location:read:'.$message['requestId'], true, self::WINDOW), 410);
            Cache::forget($pending);
            return $message['result'] + ['expiresAt' => $message['expiresAt']];
        }

        $audience = $client ? 'customer' : 'dispatch';
        abort_unless(Cache::add("location:cooldown:$id:$audience", true, 60), 429);
        $prompt = ['requestId' => (string) Str::uuid(), 'assignmentId' => $id, 'requestedBy' => $audience,
            'expiresAt' => min(now()->timestamp + self::WINDOW, Carbon::parse($stop->expires_at)->timestamp)];
        Cache::put('location:pending:'.$prompt['requestId'], $binding + ['requestedAt' => now()->timestamp, 'expiresAt' => $prompt['expiresAt']], self::WINDOW);
        try {
            $this->gateway->prompt($stop, ['type' => 'location.request'] + $prompt);
        } catch (\RuntimeException|\Illuminate\Http\Client\ConnectionException $e) {
            abort(503, 'Location unavailable.');
        }
        return $prompt;
    }

    private function publisher(Request $request, int $id, Operator $operator): object
    {
        $job = $this->job($request, $id);
        $stop = $this->active($job, $operator);
        abort_unless($stop->device_hash === $operator->deviceHash, 403);
        return $stop;
    }

    public function live(Request $request, int $id, string $operation, Operator $operator): array
    {
        return app(LiveLocation::class)->operator($request, $this->publisher($request, $id, $operator), $operation);
    }

    public function reply(Request $request, int $id, Operator $operator): array
    {
        $stop = $this->publisher($request, $id, $operator);
        $input = Validator::make($request->json()->all(), [
            'accuracyMeters' => 'required_if:decision,share|prohibited_if:decision,decline|numeric|gt:0|max:100',
            'requestId' => 'required|uuid', 'decision' => 'required|in:share,decline',
            'foreground' => 'accepted_if:decision,share', 'consent' => 'accepted_if:decision,share',
            'latitude' => 'required_if:decision,share|prohibited_if:decision,decline|numeric|between:-90,90',
            'longitude' => 'required_if:decision,share|prohibited_if:decision,decline|numeric|between:-180,180',
            'capturedAt' => 'required_if:decision,share|integer|between:'.(now()->timestamp - self::FRESH + 1).','.now()->timestamp,
        ])->validate();
        $requestId = $input['requestId'];
        $binding = Cache::get('location:pending:'.$requestId);
        abort_unless($binding && $binding['assignmentId'] === $id && $binding['revision'] == $stop->revision
            && $binding['session'] === $stop->session_id && $binding['expiresAt'] > now()->timestamp, 410);
        $expiresAt = min($binding['expiresAt'], now()->timestamp + self::FRESH);
        if ($input['decision'] === 'share') {
            abort_unless($input['capturedAt'] >= $binding['requestedAt'], 422, 'Obtain a fresh location.');
        }
        unset($binding['expiresAt'], $binding['requestedAt']);
        $result = ['status' => 'unavailable'];
        if ($input['decision'] === 'share') {
            $expiresAt = min($expiresAt, $input['capturedAt'] + self::FRESH);
            $result = ['status' => 'shared', 'latitude' => round($input['latitude'], 3),
                'longitude' => round($input['longitude'], 3), 'capturedAt' => (int) $input['capturedAt']];
        }
        abort_unless(Cache::add('location:reply:'.$requestId, true, self::WINDOW), 410);
        $envelope = Crypt::encryptString(json_encode(['locationBinding' => $binding] +
            compact('requestId', 'expiresAt', 'result'), JSON_THROW_ON_ERROR));
        try {
            $this->gateway->publish([$binding['channel']], ['type' => 'location.ready'] + compact('requestId', 'envelope'));
        } catch (\RuntimeException|\Illuminate\Http\Client\ConnectionException $e) {
            abort(503, 'Location unavailable.');
        }
        return ['accepted' => true];
    }
}
