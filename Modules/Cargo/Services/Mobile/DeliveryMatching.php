<?php

namespace Modules\Cargo\Services\Mobile;

use App\Models\User;
use Illuminate\Support\Facades\{Cache, DB};
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Modules\Cargo\Entities\{Shipment, ShipmentDispatchEntry};
use Modules\Cargo\Services\ShipmentDispatchService;
use Modules\CustomerPortalApi\Models\PortalQuote;
use Modules\CustomerPortalApi\Services\BookingServiceArea;
use Modules\CustomerPortalApi\Services\Portal\StagingDeviceGrant;
use Modules\Users\Services\ImpersonationService;

final class DeliveryMatching
{
    public static function enabled(int $branch): bool
    {
        $hub = config('nwc_matching.hubs')[$branch] ?? null;
        return app()->environment('staging') && StagingDeviceGrant::enabled()
            && config('nwc_matching.enabled') === true && config('nwc_matching.automatic') === true
            && is_array($hub) && app(BookingServiceArea::class)->contains('local', $hub['lat'] ?? null, $hub['lon'] ?? null);
    }

    // A branch must explicitly opt in. Never infer custody from vehicle artwork.
    public static function direct(int $branch, int $grams): bool
    {
        $limit = config('nwc_matching.hubs')[$branch]['rider_max_g'] ?? null;
        return self::enabled($branch) && is_int($limit) && $grams > 0 && $grams <= $limit;
    }

    public static function riderTrip(Shipment $shipment, int $grams): bool
    {
        if (!self::direct($shipment->branch_id,$grams)) return false;
        $booking = LocalDeliveryBill::booking($shipment);
        if (!$booking) return false;
        $draft = LocalDeliveryBill::portalDraft($shipment,$booking);
        if (!$draft) return false;
        $quote = $draft->quote_id ? PortalQuote::find($draft->quote_id) : null;
        if ($draft->quote_id && !$quote) return false;
        // An explicitly requested van cannot be replaced with a scooter.
        foreach ([$quote?->snapshot['request']['vehicleType'] ?? null,
                  $booking->payload['pricing']['request']['vehicleType'] ?? null,
                  $booking->payload['form']['vehicleType'] ?? null] as $type) {
            if ($type !== null && $type !== 'scooter') return false;
        }
        return true;
    }

    // Go ranks all nearby Agents in a configured service area in a single request.
    // The local observation retains its actual branch for custody and team checks.
    private static function engineScope(string $role, int $branch): string
    {
        $pool = config('nwc_matching.hubs')[$branch]['rider_pool'] ?? null;
        return $role.'_'.($role === 'agent' && is_int($pool) && $pool > 0 ? $pool : $branch);
    }

    public static function serves(int $home, int $pickup, int $grams): bool
    {
        if (!self::direct($pickup,$grams)) return false;
        if ($home === $pickup) return true;
        $hubs = config('nwc_matching.hubs');
        $pool = $hubs[$pickup]['rider_pool'] ?? null;
        return is_int($pool) && $pool > 0 && ($hubs[$home]['rider_pool'] ?? null) === $pool
            && self::direct($home,$grams);
    }

    // Only dispatch can confirm a match for a route.
    // Do not expose identities, positions or fleet counts in a customer quote.
    public function unavailableNow(int $grams = 1, ?string $vehicle = null, ?int $branch = null): bool
    {
        $fleet = config('nwc_matching.fleet', []);
        $hubs = config('nwc_matching.hubs', []);
        if (!$fleet || !$hubs || !is_array($fleet) || !is_array($hubs)) return false;
        $branches = array_filter(array_keys($hubs), fn ($id) => is_int($id) && self::enabled($id));
        $rider = in_array($vehicle,[null,'scooter'],true);
        if ($branch) {
            $branches = array_filter($branches, fn ($id) => $id === $branch
                || ($rider && self::serves($id,$branch,$grams)));
        }
        if (!$branches) return false;

        $online = DB::table('mobile_availability as a')
            ->join('mobile_access_events as g', 'g.id', '=', 'a.grant_id')
            ->whereIn('g.branch_id', $branches)->whereIn('g.app', ['agent', 'driver'])
            ->where('a.available', true)->where('g.granted', true)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('mobile_access_events as newer')
                ->whereColumn('newer.user_id', 'g.user_id')->whereColumn('newer.app', 'g.app')
                ->whereColumn('newer.id', '>', 'g.id'))
            ->get(['g.branch_id', 'g.app', 'g.id', 'a.revision']);
        $roles = [];
        foreach ($online as $grant) {
            if (!isset($fleet[$grant->id])) continue;
            $fix = $this->observation($this->opaque('grant:'.$grant->id), $grant->app.'_'.$grant->branch_id, $grams);
            if (!$fix || $fix['revision'] != $grant->revision) continue;
            if ($rider && self::direct($branch ?: $grant->branch_id,$grams)) {
                if ($grant->app === 'agent' && ($fleet[$grant->id]['direct'] ?? false) === true) return false;
                continue;
            }
            $roles[$grant->branch_id][$grant->app] = true;
            if (count($roles[$grant->branch_id]) === 2) return false;
        }
        return true;
    }

    /** Do not treat the item-count fallback on older unweighed bookings as kilograms. */
    public static function defaultLoad(Shipment $shipment): ?int
    {
        if (!self::enabled($shipment->branch_id) || $shipment->captain_id
            || $shipment->status_id != Shipment::APPROVED_STATUS) return null;
        $booking = LocalDeliveryBill::booking($shipment);
        $draft = $booking ? LocalDeliveryBill::portalDraft($shipment, $booking) : null;
        if (!$draft) return null;
        $rows = collect($booking->payload['cargoRows'] ?? []);
        if ($rows->isEmpty() || $rows->contains(fn ($row) => (float) ($row['weight'] ?? 0) <= 0)) {
            $quote = $draft->quote_id ? PortalQuote::find($draft->quote_id) : null;
            if ((float) ($quote?->snapshot['request']['cargo']['totalWeight'] ?? 0) <= 0) return null;
        }
        $grams = (int) ceil(1000 * max((float) $booking->total_weight, (float) $shipment->total_weight));
        return $grams > 0 && $grams <= 100000000 ? $grams : null;
    }

    // The fleet vehicle identifier is private. Only allow public artwork categories.
    public static function mapClass(int $grant): ?string
    {
        $type = config('nwc_matching.fleet', [])[$grant]['map_class'] ?? null;
        return in_array($type, ['scooter','small_van','cargo_van'], true) ? $type : null;
    }

    /** Anonymous markers for consenting agents. Slots are local to a rounded cell, never operator IDs. */
    public function nearbyAreas(int $customer, float $lat, float $lon): array
    {
        if (config('nwc_matching.mobile_checkins') !== true ||
            !app(BookingServiceArea::class)->contains('local',$lat,$lon)) return [];
        $areas = $slots = $seenVehicles = [];
        $fleet = config('nwc_matching.fleet', []);
        $grants = DB::table('mobile_access_events')->whereIn('id',array_keys($fleet))
            ->where('app','agent')->where('granted',true)->where('user_id','!=',$customer)->get();
        foreach ($grants as $grant) {
            if (!self::enabled($grant->branch_id)) continue;
            $row = $this->observation($this->opaque('grant:'.$grant->id),'agent_'.$grant->branch_id,1);
            if (empty($row['area']) || empty($row['device'])) continue;
            [$y,$x] = $row['area'];
            $distance = hypot(($y-round($lat,2))*111, ($x-round($lon,2))*107);
            if ($distance > 5) continue;
            try {
                $op = Operator::current($grant->user_id,'agent');
            } catch (HttpExceptionInterface $e) {
                if (in_array($e->getStatusCode(),[403,404],true)) continue;
                throw $e;
            }
            $status = $op->availability();
            if ($op->grant->id != $grant->id || !$status['available'] || $status['revision'] !== $row['revision']
                || !$this->deviceCurrent($op,$row['device'])
                || !(MatchingConsent::active($op,$row['device'],$row['consentId'],$row['revision'],$row['until']-60)['showArea'] ?? false)) continue;
            $vehicle = $fleet[$grant->id]['vehicle'];
            $aliases = array_keys(array_filter($fleet,fn($item)=>($item['vehicle'] ?? null) === $vehicle));
            $ids = DB::table('mobile_access_events')->where('user_id',$grant->user_id)->orWhereIn('id',$aliases)->select('id');
            if (DB::table('mobile_assignments')->whereNotNull('active_shipment')
                ->where(fn($q)=>$q->whereIn('agent_grant',$ids)->orWhereIn('driver_grant',$ids))->exists()) continue;
            if (isset($seenVehicles[$vehicle])) continue;
            $seenVehicles[$vehicle] = true;
            $key = $y.','.$x;
            $slot = $slots[$key] ?? 0;
            $slots[$key] = $slot + 1;
            $class = self::mapClass($grant->id);
            $areas[] = ['latitude'=>$y,'longitude'=>$x,'expiresAt'=>min(time()+20,$row['until'])]
                + ($slot ? ['slot'=>$slot] : [])
                + ($class ? ['vehicleClass'=>$class] : []);
        }
        $distanceTo = fn($a) => hypot(($a['latitude']-$lat)*111, ($a['longitude']-$lon)*107);
        usort($areas,fn($a,$b) => $distanceTo($a) <=> $distanceTo($b));
        return array_slice($areas,0,48);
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
    public function observe(array $frame, ?string $deviceHash = null, ?string $consentId = null): array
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
        // Unleased HTTP observations and the trusted CLI cannot bypass an
        // active mobile-consent pilot. The CLI remains available in separate rehearsals.
        if ($deviceHash !== null || $consentId !== null) {
            abort_unless($deviceHash && $consentId && MatchingConsent::active($operator,$deviceHash,$consentId,
                $available['revision'],(int)$f['observed_at']),409,'Matching consent ended. Start again.');
        } else {
            abort_if(config('nwc_matching.mobile_checkins') === true,403,'Mobile matching requires device consent.');
        }
        $scope = $grant->app.'_'.$grant->branch_id;
        $id = $this->opaque('grant:'.$grant->id);
        $vehicle = $this->opaque('vehicle:'.$f['vehicle']);
        $result = app(CollectionPlanner::class)->courier($id, $vehicle, self::engineScope($grant->app,$grant->branch_id), $f['capacity_g'],
            $this->point($f['position']), gmdate('Y-m-d\TH:i:s\Z', $f['observed_at']));
        // The engine call is outside locks. Publish Laravel eligibility only if the
        // same grant, device and availability survived it, and never extend the fix.
        DB::transaction(function () use ($grant,$available,$until,$id,$scope,$vehicle,$f,$deviceHash,$consentId) {
            $operator = Operator::current($grant->user_id, $grant->app);
            $current = $operator->availability();
            abort_unless(self::enabled($grant->branch_id) && $operator->grant->id == $grant->id
                && $current['available'] && $current['revision'] === $available['revision']
                && $until > time() && $this->deviceCurrent($operator,$deviceHash),409);
            $old = Cache::get('courier:'.$id);
            abort_if($old && ($old['until'] > $until
                || ($old['until'] === $until && (($old['device'] ?? null) !== $deviceHash
                    || ($consentId !== null && ($old['consentId'] ?? null) === $consentId)))),409);
            // Revalidate and renew under the same identity lock used by withdrawal
            // and team selection. A late engine response cannot resurrect an ended lease.
            if ($deviceHash !== null) {
                MatchingConsent::renew($operator,$deviceHash,$consentId,$current['revision'],(int)$f['observed_at']);
            } else {
                abort_if(config('nwc_matching.mobile_checkins') === true,403);
            }
            // Only an explicit, device-bound map opt-in creates a coarse cell.
            $area = null;
            if ($deviceHash && $grant->app === 'agent' &&
                (MatchingConsent::active($operator,$deviceHash,$consentId,$current['revision'],(int)$f['observed_at'])['showArea'] ?? false)) {
                $area = [round((float)$f['position']['lat'],2),round((float)$f['position']['lon'],2)];
            }
            abort_unless(Cache::put('courier:'.$id, ['area'=>$area] + ['grant'=>$grant->id, 'user'=>$grant->user_id, 'scope'=>$scope,
                'revision'=>$current['revision'], 'vehicle'=>$vehicle, 'until'=>$until,
                'capacity'=>$f['capacity_g'], 'device'=>$deviceHash, 'consentId'=>$consentId], max(1,$until-time())),503,'Matching eligibility unavailable.');
        },3);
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
            && (($awaitPayment && !$s->paid) || LocalDeliveryBill::cleared($s)
                || (self::riderTrip($s,$grams) && RiderFare::pending($s))) && $b->pickup_address === $s->client_address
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
        if (self::riderTrip($s,$grams)) return [$from,$to];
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

    /** Device-backed observations cannot survive logout/password change. Trusted CLI
     * observations have no device, and remain restricted to configured fleet grants. */
    private function deviceCurrent(Operator $operator, ?string $device): bool
    {
        if ($device === null) return true;
        $row = DB::table('staging_mobile_grants')->where('device_hash',$device)
            ->where('role',$operator->grant->app)->where('access_version',$operator->grant->id)
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->sharedLock())->first();
        return StagingDeviceGrant::matches($row,$operator->user);
    }

    private function observation(string $id, string $scope, int $grams): ?array
    {
        $row = Cache::get('courier:'.$id);
        if (!is_array($row) || ($row['scope'] ?? null) !== $scope
            || ($row['until'] ?? 0) <= time() || ($row['capacity'] ?? 0) < $grams
            || !array_key_exists('device',$row)
            || ($row['device'] === null && config('nwc_matching.mobile_checkins') === true)
            || ($row['device'] !== null && (!is_string($row['consentId'] ?? null)
                || config('nwc_matching.mobile_checkins') !== true))
            || empty($row['grant']) || empty($row['user']) || empty($row['revision'])
            || $id !== $this->opaque('grant:'.$row['grant'])) return null;
        $equipment = config('nwc_matching.fleet')[$row['grant']] ?? null;
        if (!is_array($equipment) || !is_string($equipment['vehicle'] ?? null)
            || !preg_match('/^[A-Za-z0-9_-]{1,80}$/D',$equipment['vehicle'])
            || (int) ($equipment['capacity_g'] ?? 0) < $grams
            || ($row['vehicle'] ?? null) !== $this->opaque('vehicle:'.$equipment['vehicle'])) return null;
        return $row;
    }

    /** Collect the bounded ranked snapshot and all configured aliases of its vehicles,
     * before opening the transaction. No network traffic or GPS under identity locks. */
    private function selectionSnapshot(array $ids, int $branch, int $grams, bool $direct = false): array
    {
        $rows = $direct ? ['agent'=>[]] : ['agent'=>[], 'driver'=>[]];
        $users = $vehicles = [];
        foreach ($rows as $role => $_) {
            $ranked = array_values(array_unique($ids[$role]));
            abort_if(count($ranked) > MatchingTeam::MAX_PER_ROLE,503,'Matching shortlist exceeds review limit. Select a team manually.');
            foreach ($ranked as $id) {
                $scope = $role.'_'.$branch;
                if ($direct) {
                    $scope = Cache::get('courier:'.$id)['scope'] ?? '';
                    if (!preg_match('/^agent_([1-9][0-9]*)$/D',$scope,$match)
                        || !self::serves((int)$match[1],$branch,$grams)) continue;
                }
                $row = $this->observation($id,$scope,$grams);
                if (!$row) continue;
                $rows[$role][$id] = $row;
                $users[] = (int) $row['user'];
                $vehicles[$row['vehicle']] = [];
            }
        }
        if (!$rows['agent'] || (isset($rows['driver']) && !$rows['driver'])) throw new TeamUnavailable;
        foreach (config('nwc_matching.fleet',[]) as $grant => $equipment) {
            if (!is_array($equipment) || !is_string($equipment['vehicle'] ?? null)) continue;
            $vehicle = $this->opaque('vehicle:'.$equipment['vehicle']);
            if (array_key_exists($vehicle,$vehicles)) $vehicles[$vehicle][] = (int) $grant;
        }
        $aliases = array_values(array_unique(array_merge(...array_values($vehicles))));
        abort_if(count($aliases) > 256,503,'Matching fleet mapping exceeds review limit. Select a team manually.');
        // Grant events are append-only. Include users of all mapped vehicle aliases
        // so two auto rounds cannot reserve the same physical vehicle via different grants.
        $users = array_merge($users, DB::table('mobile_access_events')->whereIn('id',$aliases)
            ->pluck('user_id')->map(fn ($user) => (int) $user)->all());
        $users = array_values(array_unique($users));
        sort($users,SORT_NUMERIC);
        return [$rows,$users,$vehicles];
    }

    private function eligibleCandidate(string $id, array $expected, string $scope, int $grams, int $shipment,
        ?int $customer, array $vehicleGrants): ?array
    {
        $row = $this->observation($id,$scope,$grams);
        // Do not use a different observation than the one snapshotted before locking.
        if (!$row || $row !== $expected || (int) $row['user'] === $customer) return null;
        try {
            $op = Operator::current($row['user'], explode('_',$scope)[0]);
        } catch (HttpExceptionInterface $error) {
            if (in_array($error->getStatusCode(),[403,404],true)) return null;
            throw $error;
        }
        $availability = $op->availability();
        if ($op->grant->id != $row['grant'] || !$availability['available']
            || $availability['revision'] !== $row['revision'] || $op->grant->app.'_'.$op->grant->branch_id !== $scope
            || ($op->grant->app === 'driver' && empty($op->grant->profile_id))
            || !$this->deviceCurrent($op,$row['device'] ?? null)
            || ($row['device'] !== null && !MatchingConsent::active($op,$row['device'],$row['consentId'],
                $row['revision'],(int)$row['until']-60))) return null;
        // A shipment-specific charge can make a generally available operator ineligible.
        try {
            (new OperatorWallet($op))->checkOffer($shipment);
        } catch (HttpExceptionInterface $error) {
            if ($error->getStatusCode() === 409) return null;
            throw $error;
        }
        $grants = DB::table('mobile_access_events')->where('user_id',$row['user'])->select('id');
        $busy = DB::table('mobile_assignments')->whereNotNull('active_shipment')
            ->where(fn ($q) => $q->whereIn('agent_grant',$grants)->orWhereIn('driver_grant',$grants)
                ->orWhereIn('agent_grant',$vehicleGrants)->orWhereIn('driver_grant',$vehicleGrants))
            ->lockForUpdate()->first();
        if ($busy || $row['until'] <= time()) return null;
        return $row + ['profile'=>$op->grant->profile_id ?? null];
    }

    private function selectTeam(array $rows, array $vehicles, int $branch, int $grams, Shipment $shipment): array
    {
        $customer = \Modules\Cargo\Entities\Client::whereKey($shipment->client_id)->where('is_archived',0)->value('user_id');
        $eligible = ['agent'=>[], 'driver'=>[]];
        foreach ($rows as $role=>$ranked) {
            foreach ($ranked as $id=>$row) {
                if (!isset($rows['driver']) && (config('nwc_matching.fleet')[$row['grant']]['direct'] ?? false) !== true) continue;
                $candidate = $this->eligibleCandidate($id,$row,$row['scope'],$grams,$shipment->id,
                    $customer === null ? null : (int) $customer,$vehicles[$row['vehicle']]);
                if ($candidate) $eligible[$role][] = $candidate;
            }
        }
        $fresh = fn ($row) => $row['until'] > time();
        if (!isset($rows['driver'])) {
            foreach ($eligible['agent'] as $agent) {
                if ($fresh($agent)) return [$agent, null];
            }
            throw new TeamUnavailable;
        }
        $team = MatchingTeam::firstCompatible(array_filter($eligible['agent'],$fresh),array_filter($eligible['driver'],$fresh));
        if (!$team) throw new TeamUnavailable;
        return $team;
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
                if ($existing->state === 'awaiting_payment' || $existing->expires_at>now()->toDateTimeString()) {
                    abort_unless($existing->actor_id==$actor->id && hash_equals($existing->fingerprint,$fingerprint),409);
                    return $existing->id;
                }
                DB::table('mobile_match_requests')->where('id',$existing->id)
                    ->update(['active_shipment'=>null,'state'=>'expired','updated_at'=>now()]);
            }
            $start = $s->paid || (self::riderTrip($s,$grams) && RiderFare::pending($s));
            $id = DB::table('mobile_match_requests')->insertGetId([
                'shipment_id'=>$s->id,'active_shipment'=>$s->id,'actor_id'=>$actor->id,'mass_g'=>$grams,
                'fingerprint'=>$fingerprint,'state'=>$start ? 'waiting' : 'awaiting_payment',
                // The non-null deadline applies only in waiting state. Settlement starts the clock.
                'expires_at'=>$start ? now()->addMinutes(15) : now(),
                'created_at'=>now(),'updated_at'=>now(),
            ]);
            // Use the same database transaction as the approval. No customer data in the queue.
            if ($start) \App\Jobs\MatchLocalShipment::dispatch($id)->onConnection('database')->onQueue('nwc-matching')->beforeCommit();
            return $id;
        });
    }

    /** Called under the settlement shipment lock. Never create approval from a payment. */
    public static function paymentConfirmed(Shipment $shipment): void
    {
        if (!app()->environment('staging') || !$shipment->paid || $shipment->booking_source !== 'online_booking') return;
        $request = DB::table('mobile_match_requests')->where('active_shipment',$shipment->id)
            ->where('state','awaiting_payment')->lockForUpdate()->first();
        if (!$request) return;
        // The worker rechecks the signed approval, receipt and current permissions before ranking.
        DB::table('mobile_match_requests')->where('id',$request->id)->update([
            'state'=>'waiting','expires_at'=>now()->addMinutes(15),'updated_at'=>now(),
        ]);
        \App\Jobs\MatchLocalShipment::dispatch($request->id)->onConnection('database')->onQueue('nwc-matching')->beforeCommit();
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
            // A new read-only round must not replay a prior no-match or stale ranking.
            $round = bin2hex(random_bytes(16));
            $roles = count($points) === 2 ? ['agent'] : ['agent','driver'];
            foreach ($roles as $i=>$role) {
                $scope = self::engineScope($role,$branch);
                $ids[$role] = $engine->delivery($scope,$this->opaque("$shipment->id:$revision:$scope:$round"),
                    $points[$i],$points[$i+1],$grams);
                if (!$ids[$role]) break;
            }
        } catch (\RuntimeException $error) {
            abort(503,'Matching unavailable. Refresh Dispatch or select a team manually.');
        }
        if (empty($ids[$roles[array_key_last($roles)]])) throw new TeamUnavailable;
        [$rows,$users,$vehicles] = $this->selectionSnapshot($ids,$branch,$grams,count($points) === 2);
        return DB::transaction(function () use ($actor,$shipment,$revision,$grams,$branch,$points,$rows,$users,$vehicles,$approval) {
            $s = Shipment::lockForUpdate()->findOrFail($shipment->id);
            // Acquire identities in stable order before the first ordinary read in
            // this transaction, so eligibility sees committed revocations/availability.
            User::whereIn('id',$users)->orderBy('id')->lockForUpdate()->get(['id']);
            abort_unless($s->branch_id == $branch && $this->journey($actor,$s,$revision,$grams) === $points,409);
            if ($approval !== null) {
                $request = DB::table('mobile_match_requests')->lockForUpdate()->find($approval);
                abort_unless($request && $request->mass_g==$grams,409);
                $actor = User::findOrFail($actor->id);
                $this->checkApproval($request,$actor,$s);
            }
            [$agent,$driver] = $this->selectTeam($rows,$vehicles,$branch,$grams,$s);
            if ($driver) app(ShipmentDispatchService::class)->send($actor,$s->id,$driver['profile']);
            if (min($agent['until'],$driver['until'] ?? PHP_INT_MAX) <= time()) throw new TeamUnavailable;
            $job = app(Dispatch::class)->offer($s->id,$agent['user'],$driver['user'] ?? null,1,15,$actor,(int)$s->refresh()->revision,0,$driver ? null : $grams);
            if (min($agent['until'],$driver['until'] ?? PHP_INT_MAX) <= time()) throw new TeamUnavailable;
            app(\App\Services\AuditLogService::class)->createLog('shipment_team_match',$s,null,[],[
                'profile'=>'dispatch.delivery','assignment_id'=>$job,'mass_g'=>$grams,
                'agent_grant'=>$agent['grant'],'driver_grant'=>$driver['grant'] ?? null,
            ],$driver ? 'Local team selected for a mobile offer.' : 'Direct local rider selected.');
            DB::table('mobile_match_requests')->where('active_shipment',$s->id)
                ->update(['active_shipment'=>null,'state'=>$approval ? 'offered' : 'superseded','assignment_id'=>$job,'updated_at'=>now()]);
            return $job;
        },3);
    }
}
