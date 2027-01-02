<?php

namespace Modules\Cargo\Services\Mobile;

use App\Models\User;
use Modules\CustomerPortalApi\Models\StagingCustomerCredential;
use Firebase\JWT\JWT;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Modules\CustomerPortalApi\Services\Portal\{PortalBffService, PortalCustomerAccess, StagingDeviceGrant, StagingOtp};
use Modules\Users\Services\MobileAccess;

final class Realtime
{
    const TTL = 300;
    const GATEWAY = 'wss://staging.newworldcargo.com/connection/websocket';

    public function enabled(): bool
    {
        return StagingDeviceGrant::enabled() && !config('app.debug')
            && strlen(config('mobile_realtime.secret')) >= 32 && strlen(config('mobile_realtime.key')) >= 32;
    }

    private function channel(object $device): string
    {
        return 'nwc.'.hash_hmac('sha256', $device->role.'|'.$device->device_hash, config('mobile_realtime.secret'));
    }

    public function ticket(Request $request, string $role): array
    {
        abort_unless(StagingDeviceGrant::enabled(), 404);
        $linked = $role === 'customer' ? StagingCustomerCredential::forOperations($request) : null;
        $device = $linked?->device() ?? StagingDeviceGrant::lookup($role, (string) $request->bearerToken());
        abort_unless($device, 401);
        if ($role === 'customer' && !$linked) {
            $portal = app(PortalBffService::class);
            $user = $portal->authenticateMobileToken($request);
            abort_unless($user && $user->verified && StagingOtp::customer($user)
                && StagingDeviceGrant::matches($device, $user), 401);
            abort_unless($portal->validMobileCsrf($request), 419);
        } elseif (!$linked) {
            Operator::session($request, $role);
        }
        abort_unless($this->enabled(), 503, 'Use REST polling.');
        $budget = 'mobile-ticket:'.$device->device_hash;
        if (RateLimiter::tooManyAttempts($budget, 15)) {
            abort(429, 'Slow down.', ['Retry-After' => (string) max(1, RateLimiter::availableIn($budget))]);
        }
        RateLimiter::hit($budget, 60);
        return $this->connection($this->channel($device));
    }

    public function viewer(Request $request, bool $dispatch): string
    {
        if ($dispatch) {
            return 'nwc.'.hash_hmac('sha256', 'dispatch|'.$request->user()->id.'|'.$request->session()->getId(), config('mobile_realtime.secret'));
        }
        $device = StagingCustomerCredential::forOperations($request)?->device()
            ?? StagingDeviceGrant::lookup('customer', (string) $request->bearerToken());
        abort_unless($device, 401);
        return $this->channel($device);
    }

    public function connection(string $channel): array
    {
        $now = time();
        $token = JWT::encode([
            'iat' => $now, 'exp' => $now + self::TTL, 'iss' => 'nwc-staging',
            'aud' => 'nwc-mobile', 'sub' => $channel, 'channels' => [$channel],
        ], config('mobile_realtime.secret'), 'HS256');
        return ['url' => self::GATEWAY, 'token' => $token, 'expiresIn' => self::TTL];
    }

    private function channels(string $role, int $id, ?int $client = null): array
    {
        if ($role === 'customer') {
            $user = User::find($id);
            $linked = StagingCustomerCredential::resolve($user);
            if ($linked && $linked->linked() && $linked->client_id == $client && StagingOtp::customer($linked)) {
                return DB::table('staging_mobile_grants')->where('role', StagingCustomerCredential::LINKED)
                    ->where('user_id', $id)->where('access_version', $client)
                    ->where('password_binding', hash('sha256', $linked->password))
                    ->get(['device_hash', 'role'])->map(fn ($d) => $this->channel($d))->all();
            }
            if (!$user || !$user->verified || !StagingOtp::customer($user)
                || app(PortalCustomerAccess::class)->clientFor($user)?->id != $client) return [];
        } else {
            $grant = DB::table('mobile_access_events')->where('app', $role)->find($id);
            if (!$grant) return [];
            $user = User::find($grant->user_id);
            if (app(MobileAccess::class)->version($user, $role) !== $id) return [];
        }
        return DB::table('staging_mobile_grants')->where('role', $role)->where('user_id', $user->id)
            ->where('password_binding', hash('sha256', $user->password))
            ->when($role !== 'customer', fn ($q) => $q->where('access_version', $id))
            ->when($role === 'customer', fn ($q) => $q->whereIn('portal_session_id',
                DB::table('customer_portal_bff_sessions')->where('user_id', $user->id)->whereNull('revoked_at')->select('id')))
            ->get(['device_hash', 'role'])->map(fn ($d) => $this->channel($d))->all();
    }

    /** Coalesce committed changes. No shipment, account, event or location data leaves Laravel. */
    public function relay(): int
    {
        if (!$this->enabled()) throw new \RuntimeException('Realtime unavailable');
        $events = DB::table('mobile_dispatch_events as e')
            ->join('mobile_assignments as a', 'a.id', '=', 'e.assignment_id')
            ->whereNull('e.relayed_at')->orderBy('e.id')->limit(100)
            ->get(['e.id','e.state','e.action','e.revision','a.agent_grant','a.driver_grant','a.customer_id','a.client_id']);
        $availability = DB::table('mobile_availability as v')
            ->join('mobile_access_events as g', 'g.id', '=', 'v.grant_id')
            ->whereNull('v.relayed_at')->limit(100)->get(['g.app','v.grant_id','v.revision']);
        $messages = DB::table('mobile_messages as m')
            ->join('mobile_assignments as a', 'a.id', '=', 'm.assignment_id')
            ->whereNull('m.relayed_at')->orderBy('m.id')->limit(100)
            ->get(['m.id','a.agent_grant','a.driver_grant','a.customer_id','a.client_id']);
        $targets = [];
        foreach ($messages as $m) {
            $targets['agent'][$m->agent_grant] = null;
            if ($m->driver_grant) $targets['driver'][$m->driver_grant] = null;
            $targets['customer'][$m->customer_id] = $m->client_id;
        }
        foreach ($events as $e) {
            $targets['agent'][$e->agent_grant] = null;
            if ($e->driver_grant && $e->state !== 'agent_offer' && $e->revision > 1) $targets['driver'][$e->driver_grant] = null;
            if (in_array($e->state, ['in_transit','awaiting_customer','delivered'], true)
                || str_starts_with($e->action, 'report_') || in_array($e->action, ['resume', 'receive_return'], true)) {
                $targets['customer'][$e->customer_id] = $e->client_id;
            }
        }
        foreach ($availability as $v) $targets[$v->app][$v->grant_id] = null;
        $channels = [];
        foreach ($targets as $role => $ids) {
            foreach ($ids as $id => $client) {
                array_push($channels, ...$this->channels($role, $id, $client));
            }
        }
        $this->publish($channels, ['type' => 'refresh']);
        if ($messages->isNotEmpty()) {
            DB::table('mobile_messages')->whereIn('id', $messages->pluck('id'))->update(['relayed_at' => now()]);
        }
        if ($events->isNotEmpty()) {
            DB::table('mobile_dispatch_events')->whereIn('id', $events->pluck('id'))->update(['relayed_at' => now()]);
        }
        foreach ($availability as $v) {
            DB::table('mobile_availability')->where('grant_id', $v->grant_id)->where('revision', $v->revision)
                ->update(['relayed_at' => now()]);
        }
        return $events->count() + $availability->count() + $messages->count();
    }

    public function refreshOwner(int $assignment): void
    {
        $job = DB::table('mobile_assignments')->whereNotNull('active_shipment')->find($assignment);
        if ($job) {
            $this->publish($this->channels('customer', $job->customer_id, $job->client_id), ['type' => 'refresh'], 0.35);
        }
    }

    public function prompt(object $stop, array $data, float $timeout = 3): void
    {
        $this->publish([$this->channel($stop)], $data, $timeout);
    }

    public function publish(array $channels, array $data, float $timeout = 3): void
    {
        foreach (array_chunk(array_unique($channels), 100) as $batch) {
            $response = Http::withHeaders(['X-API-Key' => config('mobile_realtime.key')])
                ->withOptions(['timeout' => $timeout, 'allow_redirects' => false, 'proxy' => '', 'curl' => [
                    CURLOPT_UNIX_SOCKET_PATH => '/run/nwc-staging-publish.sock',
                ]])->post('http://localhost/api/broadcast', [
                    'channels' => $batch, 'data' => $data,
                ]);
            $replies = $response->json('result.responses');
            if (!$response->successful() || !is_array($replies) || count($replies) !== count($batch)
                || collect($replies)->contains(fn ($item) => isset($item['error']))) {
                throw new \RuntimeException('Gateway did not acknowledge publication');
            }
        }
    }
}
