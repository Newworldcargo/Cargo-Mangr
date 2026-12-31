<?php

namespace Modules\Cargo\Services\Mobile;

use App\Models\User;
use Illuminate\Support\Facades\{Cache, DB};
use Modules\Cargo\Entities\{Shipment, ShipmentDispatchEntry};
use Modules\Cargo\Services\ShipmentDispatchService;
use Modules\CustomerPortalApi\Services\BookingServiceArea;
use Modules\CustomerPortalApi\Services\Portal\StagingDeviceGrant;
use Modules\Users\Services\ImpersonationService;

final class DeliveryMatching
{
    public static function enabled(int $branch): bool
    {
        return app()->environment('staging') && StagingDeviceGrant::enabled()
            && config('nwc_matching.enabled') === true && config('nwc_matching.automatic') === true
            && isset(config('nwc_matching.hubs')[$branch]);
    }

    private function opaque(string $value): string
    {
        return hash_hmac('sha256', $value, config('app.key'));
    }

    private function point(array $point): array
    {
        abort_unless(app(BookingServiceArea::class)->contains('local', $point['lat'] ?? null, $point['lon'] ?? null),
            409, 'Check the approved service locations.');
        return ['lat'=>(float)$point['lat'], 'lon'=>(float)$point['lon']];
    }

    /** Trusted fleet adapter only. The caller verifies dedicated equipment and consent. */
    public function observe(array $frame): array
    {
        $f = validator($frame, [
            'grant'=>'required|integer|min:1', 'role'=>'required|in:agent,driver',
            'vehicle'=>['required','string','regex:/^[A-Za-z0-9_-]{1,80}$/D'],
            'capacity_g'=>'required|integer|between:1,100000000', 'position'=>'required|array:lat,lon',
            'availability_revision'=>'sometimes|integer|min:1',
            'observed_at'=>'required|integer', 'consent'=>'required|accepted',
        ])->validate();
        $grant = DB::table('mobile_access_events')->where('app',$f['role'])->find($f['grant']);
        abort_unless($grant && self::enabled($grant->branch_id), 403);
        $operator = Operator::current($grant->user_id, $grant->app);
        $available = $operator->availability();
        $until = (int)$f['observed_at'] + 60;
        abort_unless($operator->grant->id == $grant->id && $available['available']
            && ($f['availability_revision'] ?? $available['revision']) == $available['revision']
            && $until > time() && $until <= time()+60, 409);
        $scope = $grant->app.'_'.$grant->branch_id;
        $id = $this->opaque('grant:'.$grant->id);
        $vehicle = $this->opaque('vehicle:'.$f['vehicle']);
        $result = app(CollectionPlanner::class)->courier($id, $vehicle, $scope, $f['capacity_g'],
            $this->point($f['position']), gmdate('Y-m-d\TH:i:s\Z', $f['observed_at']));
        // Retain no GPS in Laravel. A new availability revision invalidates this observation.
        Cache::put('courier:'.$id, ['grant'=>$grant->id, 'user'=>$grant->user_id, 'scope'=>$scope,
            'revision'=>$available['revision'], 'vehicle'=>$vehicle, 'until'=>$until, 'capacity'=>$f['capacity_g']], 60);
        return $result;
    }

    /** Only approved endpoint combinations. Never infer a warehouse from a customer address. */
    public static function truckOptions(int $branch): array
    {
        if (!app()->environment('staging') || !StagingDeviceGrant::enabled() || config('nwc_matching.enabled') !== true) return [];
        $options = ['customer_customer'=>'Customer to customer'];
        $warehouse = is_array(config('nwc_matching.warehouses')[$branch] ?? null);
        $hub = is_array(config('nwc_matching.hubs')[$branch] ?? null);
        if ($warehouse) {
            $options['customer_warehouse'] = 'Customer to warehouse';
            $options['warehouse_customer'] = 'Warehouse to customer';
        }
        if ($hub) $options['agent_customer'] = 'Agent to customer';
        if ($hub && $warehouse) $options['customer_agent_warehouse'] = 'Customer via agent to warehouse';
        return $options;
    }

    private function bookingPins(User $actor, Shipment $s, int $revision, int $grams, bool $awaitPayment = false): array
    {
        abort_unless(self::truckOptions($s->branch_id) && !app(ImpersonationService::class)->isActive()
            && app(ShipmentDispatchService::class)->canManage($actor,$s),403);
        abort_unless((int)$s->revision === $revision && !$s->captain_id && !$s->mission_id && !$s->consignment_id
            && !$s->is_flagged && $s->status_id == Shipment::APPROVED_STATUS
            && ShipmentDispatchEntry::where('shipment_id',$s->id)->exists()
            && !DB::table('mobile_assignments')->where('shipment_id',$s->id)->exists(),409);
        $b = LocalDeliveryBill::booking($s);
        abort_unless($b && $b->reference === $s->order_id && LocalDeliveryBill::portalDraft($s,$b)
            && (($awaitPayment && !$s->paid) || LocalDeliveryBill::cleared($s)) && $b->pickup_address === $s->client_address
            && $b->destination_address === $s->reciver_address && ($b->payload['service'] ?? '') === 'local'
            && $grams >= max(1, round(1000 * max($b->total_weight, $s->total_weight))) && $grams <= 100000000,409);
        $form = $b->payload['form'] ?? [];
        abort_unless(($form['pickup'] ?? null) === $s->client_address && ($form['destination'] ?? null) === $s->reciver_address,409);
        $point = fn ($key) => $this->point(['lat'=>$form[$key.'Latitude'] ?? null,'lon'=>$form[$key.'Longitude'] ?? null]);
        return [$point('pickup'), $point('destination')];
    }

    private function journey(User $actor, Shipment $s, int $revision, int $grams): array
    {
        abort_unless(self::enabled($s->branch_id),403);
        [$from,$to] = $this->bookingPins($actor,$s,$revision,$grams);
        return [$from,$this->point(config('nwc_matching.hubs')[$s->branch_id]),$to];
    }

    public function preview(User $actor, Shipment $s, int $revision, int $grams, string $scenario): array
    {
        $branch = (int)$s->branch_id;
        abort_unless(isset(self::truckOptions($branch)[$scenario]),422);
        [$from,$to] = $this->bookingPins($actor,$s,$revision,$grams);
        $manifest = ['reference'=>$this->opaque("shipment:$s->id:$revision"), 'scenario'=>$scenario,
            'branch'=>$branch, 'mass_g'=>$grams];
        if (str_starts_with($scenario,'customer_')) $manifest['pickup'] = $from;
        if (str_ends_with($scenario,'_customer')) $manifest['destination'] = $to;
        if (str_contains($scenario,'agent')) $manifest['agent'] = $this->point(config('nwc_matching.hubs')[$branch]);
        if (str_contains($scenario,'warehouse')) $manifest['warehouse'] = $this->point(config('nwc_matching.warehouses')[$branch]);
        try {
            $legs = app(CollectionPlanner::class)->truckPreview($manifest);
        } catch (\RuntimeException $error) {
            abort(503,'Truck planning is unavailable.');
        }
        // Only disclose availability to staff. An engine ID is not a Laravel driver profile.
        return array_map(static fn ($leg) => ['resource'=>$leg['resource'],'available'=>$leg['shortlist_count'] > 0],$legs);
    }

    private function select(array $ids, string $scope, int $grams, ?array $other): array
    {
        foreach ($ids as $id) {
            $row = Cache::get('courier:'.$id);
            if (!$row || $row['scope'] !== $scope || $row['until'] <= time() || $row['capacity'] < $grams
                || $id !== $this->opaque('grant:'.$row['grant'])
                || ($other && ($row['user'] == $other['user'] || $row['vehicle'] === $other['vehicle']))) continue;
            $op = Operator::current($row['user'], explode('_',$scope)[0]);
            $availability = $op->availability();
            if ($op->grant->id != $row['grant'] || !$availability['available']
                || $availability['revision'] !== $row['revision'] || $op->grant->app.'_'.$op->grant->branch_id !== $scope) continue;
            $grants = DB::table('mobile_access_events')->where('user_id',$row['user'])->select('id');
            if (DB::table('mobile_assignments')->whereNotNull('active_shipment')
                ->where(fn ($q) => $q->whereIn('agent_grant',$grants)->orWhereIn('driver_grant',$grants))
                ->lockForUpdate()->first()) continue;
            return $row + ['profile'=>$op->grant->profile_id ?? null];
        }
        throw new TeamUnavailable;
    }

    private function approvalFingerprint(User $actor, Shipment $s, int $grams): string
    {
        abort_unless(self::enabled($s->branch_id) && $actor->verified,403);
        $pins = $this->bookingPins($actor,$s,(int)$s->revision,$grams,true);
        $booking = LocalDeliveryBill::booking($s);
        $invoice = \App\Models\Transxn::where('shipment_id',$s->id)->latest('id')->first();
        abort_unless($booking->status==='accepted' && $booking->branch_id==$s->branch_id && $booking->client_id==$s->client_id
            && $invoice && in_array($invoice->status,['pending','completed'],true) && $invoice->currency==='ZMW'
            && $invoice->total>0 && $invoice->total==$booking->quoted_amount,409);
        return $this->opaque(json_encode([$s->id,$s->branch_id,$s->client_id,$booking->id,$invoice->id,
            (string)$invoice->total,$booking->payload,$pins,$grams,config('nwc_matching.hubs')[$s->branch_id]],JSON_THROW_ON_ERROR));
    }

    public function checkApproval(object $request, User $actor, Shipment $s): void
    {
        abort_unless($request->active_shipment==$s->id && $request->actor_id==$actor->id && $request->state==='waiting'
            && $request->expires_at>now()->toDateTimeString()
            && hash_equals($request->fingerprint,$this->approvalFingerprint($actor,$s,$request->mass_g)),409);
    }

    public function queue(User $actor, int $shipment, int $revision, int $grams): int
    {
        return DB::transaction(function () use ($actor,$shipment,$revision,$grams) {
            $s = Shipment::lockForUpdate()->findOrFail($shipment);
            abort_unless((int)$s->revision===$revision,409);
            $fingerprint = $this->approvalFingerprint($actor,$s,$grams);
            $existing = DB::table('mobile_match_requests')->where('active_shipment',$s->id)->lockForUpdate()->first();
            if ($existing) {
                if ($existing->expires_at>now()->toDateTimeString()) {
                    abort_unless($existing->actor_id==$actor->id && hash_equals($existing->fingerprint,$fingerprint),409);
                    return $existing->id;
                }
                DB::table('mobile_match_requests')->where('id',$existing->id)
                    ->update(['active_shipment'=>null,'state'=>'expired','updated_at'=>now()]);
            }
            $id = DB::table('mobile_match_requests')->insertGetId([
                'shipment_id'=>$s->id,'active_shipment'=>$s->id,'actor_id'=>$actor->id,'mass_g'=>$grams,
                'fingerprint'=>$fingerprint,'state'=>'waiting','expires_at'=>now()->addMinutes(15),
                'created_at'=>now(),'updated_at'=>now(),
            ]);
            // Use the same database transaction as the approval. No customer data in the queue.
            \App\Jobs\MatchLocalShipment::dispatch($id)->onConnection('database')->onQueue('nwc-matching')->beforeCommit();
            return $id;
        });
    }

    public function cancel(User $actor, int $shipment, int $id): void
    {
        DB::transaction(function () use ($actor,$shipment,$id) {
            $s = Shipment::lockForUpdate()->findOrFail($shipment);
            abort_unless(app(ShipmentDispatchService::class)->canManage($actor,$s)
                && !app(ImpersonationService::class)->isActive(),403);
            abort_unless(DB::table('mobile_match_requests')->where('id',$id)->where('active_shipment',$shipment)
                ->update(['active_shipment'=>null,'state'=>'cancelled','updated_at'=>now()]),409);
            app(\App\Services\AuditLogService::class)->createLog('shipment_match_cancelled',$s,null,[],['request_id'=>$id]);
        });
    }

    public function offer(User $actor, Shipment $shipment, int $revision, int $grams, ?int $approval = null): int
    {
        $points = $this->journey($actor,$shipment,$revision,$grams);
        $branch = $shipment->branch_id;
        // Never hold database locks during a network call.
        try {
            $engine = app(CollectionPlanner::class);
            foreach (['agent','driver'] as $i=>$role) {
                $scope = $role.'_'.$branch;
                $ids[$role] = $engine->delivery($scope,$this->opaque("$shipment->id:$revision:$scope"),
                    $points[$i],$points[$i+1],$grams);
                if (!$ids[$role]) break;
            }
        } catch (\RuntimeException $error) {
            abort(503,'Matching unavailable. Refresh Dispatch or select a team manually.');
        }
        if (empty($ids['driver'])) throw new TeamUnavailable;
        return DB::transaction(function () use ($actor,$shipment,$revision,$grams,$branch,$points,$ids,$approval) {
            $s = Shipment::lockForUpdate()->findOrFail($shipment->id);
            abort_unless($s->branch_id == $branch && $this->journey($actor,$s,$revision,$grams) === $points,409);
            if ($approval !== null) {
                $request = DB::table('mobile_match_requests')->lockForUpdate()->find($approval);
                abort_unless($request && $request->mass_g==$grams,409);
                $actor = User::findOrFail($actor->id);
                $this->checkApproval($request,$actor,$s);
            }
            $agent = $this->select($ids['agent'],'agent_'.$branch,$grams,null);
            $driver = $this->select($ids['driver'],'driver_'.$branch,$grams,$agent);
            app(ShipmentDispatchService::class)->send($actor,$s->id,$driver['profile']);
            abort_unless(min($agent['until'],$driver['until']) > time(),409);
            $job = app(Dispatch::class)->offer($s->id,$agent['user'],$driver['user'],1,15,$actor,(int)$s->refresh()->revision,0);
            app(\App\Services\AuditLogService::class)->createLog('shipment_team_match',$s,null,[],[
                'profile'=>'dispatch.delivery','assignment_id'=>$job,'mass_g'=>$grams,
                'agent_grant'=>$agent['grant'],'driver_grant'=>$driver['grant'],
            ],'Local team selected for a mobile offer.');
            DB::table('mobile_match_requests')->where('active_shipment',$s->id)
                ->update(['active_shipment'=>null,'state'=>$approval ? 'offered' : 'superseded','assignment_id'=>$job,'updated_at'=>now()]);
            return $job;
        },3);
    }
}
