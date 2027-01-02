<?php

namespace Modules\Cargo\Services\Mobile;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Cargo\Entities\{Client, ClientShipmentLog, Shipment, ShipmentDispatchEntry, ShipmentLog};
use Modules\Cargo\Services\ShipmentDispatchService;
use Modules\CustomerPortalApi\Models\StagingCustomerCredential;
use Modules\CustomerPortalApi\Services\Portal\StagingDeviceGrant;
use Modules\CustomerPortalApi\Services\Portal\PortalCustomerAccess;
use Modules\CustomerPortalApi\Services\Portal\StagingOtp;

final class Dispatch
{
    use HandlesDeliveryIncidents;

    // One directed offer per shipment. Both operators commit before custody begins.
    private const STEPS = [
        'agent_offer' => ['agent', ['accept' => 'driver_offer', 'decline' => 'declined']],
        'driver_offer' => ['driver', ['accept' => 'assigned', 'decline' => 'declined']],
        'assigned' => ['agent', ['collect' => 'collected']],
        'collected' => ['agent', ['release' => 'handover']],
        'handover' => ['driver', ['receive' => 'in_transit']],
        'in_transit' => ['driver', ['present' => 'awaiting_customer']],
        'awaiting_customer' => ['customer', ['confirm' => 'delivered']],
    ];

    public static function direct(object $job): bool
    {
        $fields = $job instanceof Shipment ? $job->getAttributes() : (array) $job;
        return array_key_exists('driver_grant', $fields) && $fields['driver_grant'] === null
            && array_key_exists('driver_id', $fields) && $fields['driver_id'] === null;
    }

    private static function steps(object $job): array
    {
        if (!self::direct($job)) return self::STEPS[$job->state] ?? [null, []];
        return match ($job->state) {
            'agent_offer' => ['agent', ['accept'=>'assigned', 'decline'=>'declined']],
            'assigned' => ['agent', ['collect'=>'in_transit']],
            'in_transit' => ['agent', ['present'=>'awaiting_customer']],
            'awaiting_customer' => self::STEPS['awaiting_customer'],
            default => [null, []],
        };
    }

    // The exact approved grant owns the assignment, even after a pool is disabled.
    // This exception cannot grant access to branch lists or to two-person jobs.
    public static function assignedTo($query, object $grant, string $prefix = ''): void
    {
        $query->where($prefix.$grant->app.'_grant',$grant->id)
            ->where(function ($scope) use ($grant,$prefix) {
                $scope->where($prefix.'branch_id',$grant->branch_id);
                if ($grant->app === 'agent') {
                    $scope->orWhere(fn ($direct) => $direct->whereNull($prefix.'driver_grant')
                        ->whereNull($prefix.'driver_id'));
                }
            });
    }

    public static function captainMatches($query, string $table): void
    {
        $query->whereColumn('a.driver_id', "$table.captain_id")
            ->orWhere(fn ($q) => $q->whereNull('a.driver_id')->whereNull('a.driver_grant')
                ->whereNull("$table.captain_id")->where("$table.booking_source",'online_booking'));
    }

    public static function actions(object $job, string $role): array
    {
        if (isset($job->incident_status)) return [];
        [$actor, $steps] = self::steps($job);
        return $actor === $role ? array_keys($steps) : [];
    }

    public static function eligible(bool $requireCollection = true, bool $allowDirect = false)
    {
        // Mission and consignment transitions have their own accounting and status rules.
        return Shipment::query()->whereNull('mission_id')
            ->when(Schema::hasColumn('shipments', 'consignment_id'), fn ($q) => $q->whereNull('consignment_id'))
            ->where('is_flagged', 0)
            ->when($requireCollection, fn ($query) => $query->where(fn ($q) => $q->where('amount_to_be_collected',0)
                ->orWhere(fn ($local) => $local->where('booking_source','online_booking')
                    ->whereExists(fn ($b) => $b->selectRaw('1')->from('online_booking_requests as ob')
                        ->whereColumn('ob.shipment_id','shipments.id')->where('ob.service','local')
                        ->whereColumn('ob.quoted_amount','shipments.amount_to_be_collected')))))
            ->whereNotNull('shipments.client_id')->when(!$allowDirect, fn ($q) => $q->whereNotNull('captain_id'));
    }

    public function offer(int $shipment, int $agent, ?int $driver, int $position, int $minutes, ?User $actor = null, ?int $revision = null, ?int $lastJob = null, ?int $directGrams = null): int
    {
        abort_unless(StagingDeviceGrant::enabled(), 404);
        abort_if($agent === $driver || $minutes < 1 || $minutes > 1440 || $position < 1, 422);
        return DB::transaction(function () use ($shipment, $agent, $driver, $position, $minutes, $actor, $revision, $lastJob, $directGrams) {
            $a = Operator::current($agent, 'agent');
            $d = $driver === null ? null : Operator::current($driver, 'driver');
            $s = self::eligible(true, !$d)->whereKey($shipment)
                ->when($d,fn ($q) => $q->where('branch_id', $a->grant->branch_id))
                ->where('captain_id', $d?->grant->profile_id)->lockForUpdate()->firstOrFail();
            if (!$d) {
                abort_unless($actor && $lastJob === 0 && $directGrams && DeliveryMatching::riderTrip($s,$directGrams)
                    && DeliveryMatching::serves($a->grant->branch_id,$s->branch_id,$directGrams)
                    && (MatchingConsent::equipment($a)['direct'] ?? false) === true,409);
            }
            abort_unless((!$d || $a->grant->branch_id == $d->grant->branch_id)
                && app(ShipmentDispatchService::class)->eligible($s)
                && (int) $s->status_id !== Shipment::RECIVED_STATUS && !in_array(strtolower(trim((string) $s->reciver_address)), ['', 'not provided', '-'], true)
                && preg_match('~^[A-Za-z0-9][A-Za-z0-9._/-]{0,79}$~D', (string) $s->code), 409);
            // An optional branch handover must finish before the next offer.
            $latest = DB::table('mobile_assignments')->where('shipment_id',$shipment)->latest('id')->lockForUpdate()->value('id');
            if ($actor) {
                abort_unless(app(ShipmentDispatchService::class)->canManage($actor,$s)
                    && !app(\Modules\Users\Services\ImpersonationService::class)->isActive(),403);
                abort_unless((int) $s->revision === $revision && (int) $latest === $lastJob,409,'Shipment changed. Refresh dispatch.');
            }
            BranchCount::checkOffer($s, $latest);
            abort_unless(LocalDeliveryBill::cleared($s) || (!$d && RiderFare::pending($s)),409,'Confirm payment before offering this delivery.');
            $dispatch = ShipmentDispatchEntry::where('shipment_id', $shipment)->lockForUpdate()->firstOrFail();
            $customer = Client::whereKey($s->client_id)->where('is_archived', 0)->value('user_id');
            abort_if(!$customer || in_array((int) $customer, [$agent, $driver], true), 409);
            $owner = User::find($customer);
            $linked = StagingCustomerCredential::resolve($owner);
            $canConfirm = $linked && $linked->linked() && $linked->password
                && $linked->client_id == $s->client_id && StagingOtp::customer($linked);
            abort_unless($owner && $owner->verified && ($canConfirm || StagingOtp::customer($owner))
                && app(PortalCustomerAccess::class)->clientFor($owner)?->id == $s->client_id, 409,
                'The customer must be eligible to confirm receipt.');
            $prior = DB::table('mobile_assignments')->where('active_shipment', $shipment)->lockForUpdate()->first();
            if ($prior) {
                abort_unless(self::expired($prior), 409, 'An assignment is still active.');
                $this->record($prior, 'dispatch', null, 'expire', 'expired');
            }
            (new OperatorWallet($a))->checkOffer($shipment);
            if ($d) (new OperatorWallet($d))->checkOffer($shipment);
            $id = DB::table('mobile_assignments')->insertGetId([
                'shipment_id' => $shipment, 'active_shipment' => $shipment, 'dispatch_id' => $dispatch->id,
                'branch_id' => $s->branch_id, 'driver_id' => $s->captain_id, 'client_id' => $s->client_id,
                'customer_id' => $customer, 'shipment_revision' => (int) $s->revision,
                'agent_grant' => $a->grant->id, 'driver_grant' => $d?->grant->id,
                'position' => $position, 'state' => 'agent_offer', 'revision' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $job = DB::table('mobile_assignments')->find($id);
            $this->record($job, 'dispatch', $actor?->id, 'offer', 'agent_offer', now()->addMinutes($minutes));
            return $id;
        }, 3);
    }

    public static function expired(object $job): bool
    {
        return $job->expires_at && Carbon::parse($job->expires_at)->lte(now());
    }

    /** Recheck the live dispatch and both authorizations before a custody change. */
    private function lockShipment(object $job, bool $requireTeam = true): Shipment
    {
        foreach ($requireTeam ? (self::direct($job) ? ['agent'] : ['agent', 'driver']) : [] as $role) {
            $id = $job->{$role.'_grant'};
            $event = DB::table('mobile_access_events')->find($id);
            abort_unless($event && Operator::current($event->user_id, $role)->grant->id == $id, 409);
        }
        // Pending custody remains reviewable even when billing eligibility
        // changes. All forward actions independently require clearance.
        $s = self::eligible(false,self::direct($job))->whereKey($job->shipment_id)->where('branch_id', $job->branch_id)
            ->where('captain_id', $job->driver_id)->where('client_id', $job->client_id)
            ->where('revision', $job->shipment_revision)->lockForUpdate()->first();
        abort_unless($s && app(ShipmentDispatchService::class)->eligible($s)
            && ((int) $s->status_id === Shipment::RECIVED_STATUS) === in_array($job->state, ['in_transit', 'awaiting_customer'], true)
            && Client::whereKey($job->client_id)->where('is_archived', 0)->where('user_id', $job->customer_id)->exists()
            && ShipmentDispatchEntry::whereKey($job->dispatch_id)->where('shipment_id', $s->id)->lockForUpdate()->first(), 409);
        return $s;
    }

    public function act(int $id, string $role, int $user, ?Operator $operator, array $input): object
    {
        abort_unless(StagingDeviceGrant::enabled() && DB::transactionLevel() > 0, 404);
        $query = DB::table('mobile_assignments')->where('id', $id);
        if ($role === 'customer') {
            $query->where('customer_id', $user);
        } else {
            self::assignedTo($query,$operator->grant);
        }
        $job = $query->lockForUpdate()->first();
        abort_unless($job, 404);
        $action = $input['action'];
        abort_if(isset($input['collection']) && !in_array($action,['present','confirm'],true),422);
        // A retry after a lost response returns the committed receipt, never another transition.
        $receipt = DB::table('mobile_dispatch_events')->where('assignment_id', $id)
            ->where('revision', $input['revision'] + 1)->where('actor', $role)->where('user_id', $user)
            ->where('action', $action)->first();
        if ($receipt) {
            self::checkEvidenceReplay($receipt, $input);
            if (in_array($action,['present','confirm'],true)) RiderFare::replay($job,$input['collection'] ?? null);
            if (in_array($action, ['collect', 'release', 'receive', 'present'], true)) {
                self::scan(Shipment::findOrFail($job->shipment_id), $input['reference'] ?? '');
            }
            return $receipt;
        }
        abort_unless($job->active_shipment && !self::expired($job) && $job->revision == $input['revision']
            && in_array($action, self::actions($job, $role), true), 409, 'Refresh the assignment.');

        abort_if(DB::table('mobile_delivery_incidents')->where('open_assignment', $id)->lockForUpdate()->first(),
            409, 'Dispatch review in progress.');
        $s = $this->lockShipment($job);
        // Revalidate settlement at every forward transition, even after pickup.
        // Declining an offer and exception/return handling must not require payment.
        if ($action !== 'decline') {
            abort_unless(LocalDeliveryBill::cleared($s) || (self::direct($job) && RiderFare::pending($s)),409,'Dispatch must verify payment before continuing this delivery.');
        }
        if ($action === 'accept') {
            if ($role === 'agent' && !self::direct($job)) {
                $driver = DB::table('mobile_access_events')->find($job->driver_grant);
                (new OperatorWallet(Operator::current($driver->user_id, 'driver')))->checkOffer($job->shipment_id);
            }
            $wallet = new OperatorWallet($operator);
            $wallet->checkOffer($job->shipment_id);
            abort_unless($operator->availability()['available'], 409, 'Set availability first.');
            $wallet->accept($job, $input['float'] ?? []);
            RiderFare::bind($job,$wallet);
        }
        $evidence = [];
        if (in_array($action, ['collect', 'release', 'receive', 'present'], true)) {
            self::scan($s, $input['reference'] ?? '');
            if (config('mobile_operations.piece_checks') || array_key_exists('counted', $input)) {
                $evidence = self::physicalCount($s, $job, $input, false);
            }
        }
        if ($action === 'present' && isset($input['collection'])) {
            RiderFare::report($job,$s,$input['collection']);
        }
        if ($action === 'confirm') {
            if (config('mobile_operations.piece_checks')) {
                $presented = DB::table('mobile_dispatch_events')->where('assignment_id',$job->id)
                    ->where('revision',$job->revision)->where('action','present')->first();
                abort_unless($presented && isset($presented->expected_pieces, $presented->counted_pieces)
                    && $presented->expected_pieces == $presented->counted_pieces
                    && (int) $presented->expected_pieces === BranchCount::expected($s->id,true),409,
                    'Dispatch must verify the parcel count before confirmation.');
            }
            RiderFare::settle($job,$s,$input['collection'] ?? null);
            OperatorWallet::delivered($job->id);
        }
        $next = self::steps($job)[1][$action];
        if ($next === 'in_transit' || $action === 'confirm') {
            $delivered = $action === 'confirm';
            $status = $delivered ? Shipment::DELIVERED_STATUS : Shipment::RECIVED_STATUS;
            $clientStatus = $delivered ? Shipment::CLIENT_STATUS_DELIVERED : Shipment::CLIENT_STATUS_OUT_FOR_DELIVERY;
            $log = ['shipment_id' => $s->id, 'created_by' => $user];
            ShipmentLog::create($log + ['from' => $s->status_id, 'to' => $status]);
            ClientShipmentLog::create($log + ['from' => $s->client_status, 'to' => $clientStatus]);
            $s->status_id = $status;
            $s->client_status = $clientStatus;
            $s->revision = $job->shipment_revision = (int) $s->revision + 1;
            $s->saveOrFail();
        }
        return $this->record($job, $role, $user, $action, $next,
            $next === 'driver_offer' ? $job->expires_at : null, $evidence);
    }

    public static function scan(Shipment $s, string $reference): void
    {
        $label = trim($reference);
        abort_unless(preg_match('~^[A-Za-z0-9][A-Za-z0-9._/-]{0,79}$~D', $label)
            && in_array($label, [$s->code, $s->barcode], true), 422, 'Invalid parcel reference.');
    }

    /** Exact observed count, not an automatic copy of the manifest quantity. */
    private static function physicalCount(Shipment $s, object $job, array $input, bool $allowMismatch): array
    {
        $expected = BranchCount::expected($s->id, true);
        abort_unless($expected !== null,409,'Dispatch must verify the package quantities.');
        $counted = $input['counted'] ?? null;
        abort_unless(is_int($counted) || (is_string($counted) && preg_match('/^(0|[1-9]\d*)$/D',$counted)),422,'Enter the physical piece count.');
        abort_unless((int) $counted >= 0 && (int) $counted <= 2147483647,422);
        // A changed package manifest cannot silently redefine an earlier custody count.
        $earlier = DB::table('mobile_dispatch_events')->where('assignment_id',$job->id)
            ->whereIn('action',['collect','release','receive','present','witness_tender'])
            ->whereNotNull('expected_pieces')->lockForUpdate()->pluck('expected_pieces');
        abort_if($earlier->contains(fn ($pieces) => (int) $pieces !== $expected),409,'Package quantities changed. Dispatch review required.');
        abort_unless($allowMismatch || (int) $counted === $expected,422,'Piece count differs. Report a problem to Dispatch.');
        return ['expected_pieces'=>$expected,'counted_pieces'=>(int) $counted];
    }

    private static function checkEvidenceReplay(object $event, array $input): void
    {
        if (isset($event->counted_pieces) || array_key_exists('counted',$input)) {
            abort_unless(isset($event->counted_pieces,$input['counted'])
                && (int) $event->counted_pieces === (int) $input['counted'],409,'Original piece count differs.');
        }
        if (isset($event->evidence_note)) {
            abort_unless(trim($input['note'] ?? '') === $event->evidence_note,409,'Original evidence differs.');
        }
    }

    private function record(object $job, string $actor, ?int $user, string $action, string $state, $expiry = null, array $evidence = []): object
    {
        $revision = $job->revision + 1;
        DB::table('mobile_assignments')->where('id', $job->id)->update([
            'revision' => $revision, 'state' => $state, 'expires_at' => $expiry, 'updated_at' => now(),
            'shipment_revision' => $job->shipment_revision,
            'active_shipment' => in_array($state, ['expired', 'declined', 'delivered', 'released', 'returned'], true) ? null : $job->shipment_id,
        ]);
        $id = DB::table('mobile_dispatch_events')->insertGetId([
            'assignment_id' => $job->id, 'revision' => $revision, 'actor' => $actor, 'user_id' => $user,
            'action' => $action, 'state' => $state, 'receipt' => (string) Str::uuid(), 'created_at' => now(),
        ] + $evidence);
        $event = DB::table('mobile_dispatch_events')->find($id);
        $this->notifyCustomer($job, $event);
        return $event;
    }

    private function notifyCustomer(object $job, object $event): void
    {
        // Only committed business facts create messages. A retry returns the
        // existing event without inserting a second notification.
        $notice = match ($event->action) {
            'present' => ['MobileDelivery', 'Confirm receipt', 'Confirm receipt only after you receive your parcel.'],
            'confirm' => ['MobileDelivery', 'Delivery confirmed', 'Your delivery receipt has been recorded.'],
            'receive_return' => ['MobileProgress', 'Parcel at branch', 'The branch has received your parcel. Contact support for next steps.'],
            'resume' => ['MobileProgress', 'Delivery resumed', 'Check your shipment for updates.'],
            default => str_starts_with($event->action, 'report_')
                ? ['MobileDeliveryException', 'Delivery paused', 'Dispatch is reviewing your delivery. No action is required.']
                : null,
        };
        if (!$notice) return;
        [$type, $title, $body] = $notice;
        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(), 'type' => $type,
            'notifiable_id' => $job->customer_id, 'notifiable_type' => (new User())->getMorphClass(),
            'data' => json_encode(['shipment_id' => $job->shipment_id, 'title' => $title, 'body' => $body], JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
