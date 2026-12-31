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
            'observed_at'=>'required|integer', 'consent'=>'required|accepted',
        ])->validate();
        $grant = DB::table('mobile_access_events')->where('app',$f['role'])->find($f['grant']);
        abort_unless($grant && self::enabled($grant->branch_id), 403);
        $operator = Operator::current($grant->user_id, $grant->app);
        $available = $operator->availability();
        $until = (int)$f['observed_at'] + 60;
        abort_unless($operator->grant->id == $grant->id && $available['available']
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

    private function journey(User $actor, Shipment $s, int $revision, int $grams): array
    {
        abort_unless(self::enabled($s->branch_id) && !app(ImpersonationService::class)->isActive()
            && app(ShipmentDispatchService::class)->canManage($actor,$s),403);
        abort_unless((int)$s->revision === $revision && !$s->captain_id && !$s->mission_id && !$s->consignment_id
            && !$s->is_flagged && $s->status_id == Shipment::APPROVED_STATUS
            && ShipmentDispatchEntry::where('shipment_id',$s->id)->exists()
            && !DB::table('mobile_assignments')->where('shipment_id',$s->id)->exists(),409);
        $b = LocalDeliveryBill::booking($s);
        abort_unless($b && $b->reference === $s->order_id && LocalDeliveryBill::portalDraft($s,$b)
            && LocalDeliveryBill::cleared($s) && $b->pickup_address === $s->client_address
            && $b->destination_address === $s->reciver_address && ($b->payload['service'] ?? '') === 'local'
            && $grams >= max(1, round(1000 * max($b->total_weight, $s->total_weight))) && $grams <= 100000000,409);
        $form = $b->payload['form'] ?? [];
        abort_unless(($form['pickup'] ?? null) === $s->client_address && ($form['destination'] ?? null) === $s->reciver_address,409);
        $point = fn ($key) => $this->point(['lat'=>$form[$key.'Latitude'] ?? null,'lon'=>$form[$key.'Longitude'] ?? null]);
        return [$point('pickup'), $this->point(config('nwc_matching.hubs')[$s->branch_id]), $point('destination')];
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
        abort(409,'No eligible team. Refresh availability or dispatch manually.');
    }

    public function offer(User $actor, Shipment $shipment, int $revision, int $grams): int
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
        abort_unless(!empty($ids['driver']),409,'No eligible team available.');
        return DB::transaction(function () use ($actor,$shipment,$revision,$grams,$branch,$points,$ids) {
            $s = Shipment::lockForUpdate()->findOrFail($shipment->id);
            abort_unless($s->branch_id == $branch && $this->journey($actor,$s,$revision,$grams) === $points,409);
            $agent = $this->select($ids['agent'],'agent_'.$branch,$grams,null);
            $driver = $this->select($ids['driver'],'driver_'.$branch,$grams,$agent);
            app(ShipmentDispatchService::class)->send($actor,$s->id,$driver['profile']);
            abort_unless(min($agent['until'],$driver['until']) > time(),409);
            $job = app(Dispatch::class)->offer($s->id,$agent['user'],$driver['user'],1,15,$actor,(int)$s->refresh()->revision,0);
            app(\App\Services\AuditLogService::class)->createLog('shipment_team_match',$s,null,[],[
                'profile'=>'dispatch.delivery','assignment_id'=>$job,'mass_g'=>$grams,
                'agent_grant'=>$agent['grant'],'driver_grant'=>$driver['grant'],
            ],'Local team selected for a mobile offer.');
            return $job;
        },3);
    }
}
