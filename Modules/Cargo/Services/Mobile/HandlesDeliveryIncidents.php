<?php

namespace Modules\Cargo\Services\Mobile;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Cargo\Entities\{ClientShipmentLog, Shipment, ShipmentLog};
use Modules\Cargo\Services\ShipmentDispatchService;
use Modules\CustomerPortalApi\Services\Portal\StagingDeviceGrant;
use Modules\Users\Services\ImpersonationService;

trait HandlesDeliveryIncidents
{
    public static function issues(string $state, string $role, bool $direct = false): array
    {
        if ($direct && $role === 'agent' && in_array($state,['in_transit','awaiting_customer'],true)) $role = 'driver';
        $parcel = ['missing', 'damaged', 'return_to_branch'];
        return match ("$state:$role") {
            'assigned:agent' => ['pickup_failed', 'reassignment'],
            'assigned:driver' => ['reassignment'],
            'collected:agent', 'handover:agent' => ['handover_failed', ...$parcel, 'reassignment'],
            'handover:driver' => ['handover_failed', 'reassignment'],
            'in_transit:driver' => ['delivery_failed', ...$parcel, 'reassignment'],
            'awaiting_customer:driver' => ['disputed_delivery', 'delivery_failed', ...$parcel],
            default => [],
        };
    }

    public static function custodian(string $state, bool $direct = false): ?string
    {
        return match ($state) {
            'collected', 'handover' => 'agent',
            'in_transit', 'awaiting_customer' => $direct ? 'agent' : 'driver',
            default => null,
        };
    }

    public function incident(Operator $operator, int $id, array $input): object
    {
        abort_unless(DB::transactionLevel() > 0 && StagingDeviceGrant::enabled(), 404);
        $role = $operator->grant->app;
        $user = $operator->user->id;
        $job = DB::table('mobile_assignments')->where(fn ($q) => self::assignedTo($q,$operator->grant))
            ->lockForUpdate()->find($id);
        abort_unless($job, 404);
        $tender = $input['action'] === 'tender';
        $action = $tender ? 'tender' : 'report_'.$input['issue'];
        $prior = DB::table('mobile_dispatch_events')->where('assignment_id', $id)
            ->where('revision', $input['revision'] + 1)->where('actor', $role)->where('user_id', $user)
            ->where('action', $action)->first();
        if ($prior) {
            if ($tender) self::scan(Shipment::findOrFail($job->shipment_id), $input['reference']);
            return $prior;
        }
        abort_unless($job->active_shipment && $job->revision == $input['revision'], 409);
        // A suspension on the other side must not prevent a current operator reporting a problem.
        $shipment = $this->lockShipment($job, false);
        $open = DB::table('mobile_delivery_incidents')->where('open_assignment', $id)->lockForUpdate()->first();
        if ($tender) {
            abort_unless($open && $open->status === 'return_authorized' && $open->custodian === $role, 409);
            self::scan($shipment, $input['reference']);
            DB::table('mobile_delivery_incidents')->where('id', $open->id)
                ->update(['status' => 'tendered', 'updated_at' => now()]);
        } else {
            abort_if($open || !in_array($input['issue'], self::issues($job->state, $role,self::direct($job)), true), 409);
        }
        $event = $this->record($job, $role, $user, $action, $job->state);
        if (!$tender) {
            DB::table('mobile_delivery_incidents')->insert([
                'assignment_id' => $id, 'open_assignment' => $id, 'issue' => $input['issue'],
                'custodian' => self::custodian($job->state,self::direct($job)), 'report_event' => $event->id,
                'status' => 'review', 'review_by' => now()->addMinutes(config('mobile_operations.incident_minutes', 30)),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('mobile_service_stops')->where('assignment_id', $id)->delete();
        }
        return $event;
    }

    // Keep ownership separate from custody. Changing the reviewer must never
    // advance the assignment revision or invalidate an operator's return scan.
    public function changeIncidentOwner(User $actor, int $shipment, array $input): void
    {
        abort_unless(StagingDeviceGrant::enabled() && !app(ImpersonationService::class)->isActive(), 403);
        DB::transaction(function () use ($actor, $shipment, $input) {
            [$job] = $this->incidentReviewContext($actor, $shipment, $input['assignment']);
            abort_unless($job->active_shipment && $job->revision == $input['revision'], 409);
            $this->lockShipment($job, false);
            $case = DB::table('mobile_delivery_incidents')->where('open_assignment', $job->id)
                ->lockForUpdate()->find($input['incident']);
            abort_unless($case, 409);
            $last = $this->incidentOwner($case->id);
            abort_unless(($last->id ?? 0) == $input['version'], 409, 'Review ownership changed. Refresh the incident.');
            $owner = $last->owner_id ?? null;
            $action = $input['operation'];
            abort_unless(match ($action) {
                'claim' => !$owner,
                'release' => $owner == $actor->id,
                'takeover' => $owner && $owner != $actor->id,
                default => false,
            }, 409);

            DB::table('mobile_incident_ownership')->insert([
                'incident_id' => $case->id, 'actor_id' => $actor->id,
                'owner_id' => $action === 'release' ? null : $actor->id,
                'action' => $action, 'note' => $input['note'] ?? null, 'created_at' => now(),
            ]);
        }, 3);
    }

    private function incidentOwner(int $incident): ?object
    {
        return DB::table('mobile_incident_ownership')->where('incident_id', $incident)
            ->latest('id')->lockForUpdate()->first();
    }

    public static function independentReviewer(User $actor, object $job): bool
    {
        return $actor->id != $job->customer_id && !DB::table('mobile_access_events')
            ->whereIn('id', [$job->agent_grant, $job->driver_grant])->where('user_id', $actor->id)->exists();
    }

    private function incidentReviewContext(User $actor, int $shipment, int $assignment): array
    {
        $job = DB::table('mobile_assignments')->where('shipment_id', $shipment)
            ->lockForUpdate()->find($assignment);
        abort_unless($job, 404);
        $s = Shipment::lockForUpdate()->findOrFail($shipment);
        abort_unless(app(ShipmentDispatchService::class)->canManage($actor, $s), 403);
        abort_unless(self::independentReviewer($actor, $job), 403);
        return [$job, $s];
    }

    public function reviewIncident(User $actor, int $shipment, array $input): object
    {
        abort_unless(StagingDeviceGrant::enabled() && !app(ImpersonationService::class)->isActive(), 403);
        return DB::transaction(function () use ($actor, $shipment, $input) {
            [$job, $s] = $this->incidentReviewContext($actor, $shipment, $input['assignment']);
            $decision = $input['decision'];
            if (in_array($decision, ['receive_return','witness_tender'], true)) self::scan($s, $input['reference']);
            $actions = match ($decision) {
                'staff_report' => ['report_staff_review'],
                'receive_return' => ['receive_return','return_count_mismatch'],
                default => [$decision],
            };
            $prior = DB::table('mobile_dispatch_events')->where('assignment_id', $job->id)
                ->where('revision', $input['revision'] + 1)->where('actor', 'dispatch')->where('user_id', $actor->id)
                ->whereIn('action', $actions)->first();
            if ($prior) {
                self::checkEvidenceReplay($prior, $input);
                return $prior;
            }
            abort_unless($job->active_shipment && $job->revision == $input['revision'], 409);
            $s = $this->lockShipment($job, $decision === 'resume');
            $case = DB::table('mobile_delivery_incidents')->where('open_assignment', $job->id)->lockForUpdate()->first();
            $note = trim($input['note'] ?? '');
            if ($decision === 'staff_report') {
                abort_unless(!$case && in_array($job->state, ['assigned','collected','handover','in_transit','awaiting_customer'], true),409);
                abort_unless(mb_strlen($note) >= 5,422);
                $event = $this->record($job, 'dispatch', $actor->id, 'report_staff_review', $job->state, null, ['evidence_note'=>$note]);
                DB::table('mobile_delivery_incidents')->insert([
                    'assignment_id'=>$job->id,'open_assignment'=>$job->id,'issue'=>'custody_unverified',
                    'custodian'=>self::custodian($job->state,self::direct($job)),'report_event'=>$event->id,'status'=>'review',
                    'decision_note'=>$note,'review_by'=>now()->addMinutes(config('mobile_operations.incident_minutes',30)),
                    'created_at'=>now(),'updated_at'=>now(),
                ]);
                DB::table('mobile_service_stops')->where('assignment_id',$job->id)->delete();
                return $event;
            }
            $expectedStatus = match ($decision) {
                'receive_return'=>'tendered', 'witness_tender'=>'return_authorized', default=>'review',
            };
            abort_unless($case && $case->status === $expectedStatus, 409);
            $last = $this->incidentOwner($case->id);
            abort_if($last?->owner_id && $last->owner_id != $actor->id, 409, 'Take over this review before deciding.');
            if (isset($input['version'])) {
                abort_unless(($last->id ?? 0) == $input['version'], 409, 'Refresh the incident before deciding.');
            }
            $next = $job->state;
            $eventAction = $decision;
            $evidence = [];
            $changes = ['updated_at' => now(), 'status' => $decision, 'open_assignment' => null];
            if ($decision !== 'receive_return') $changes['decision_note'] = $input['note'];
            switch ($decision) {
                case 'resume':
                    abort_unless(LocalDeliveryBill::cleared($s) || (self::direct($job) && RiderFare::pending($s)), 409, 'Dispatch must verify payment before resuming delivery.');
                    // Re-present a disputed parcel before inviting another confirmation.
                    if ($next === 'handover') $next = 'collected';
                    if ($next === 'awaiting_customer') $next = 'in_transit';
                    break;
                case 'reassign':
                    abort_unless($job->state === 'assigned' && !$case->custodian, 409);
                    if (self::direct($job) && RiderFare::find($s->id)) {
                        abort_unless(DB::table('local_rider_fares')->where('assignment_id',$job->id)
                            ->whereNull('reported_at')->whereNull('settled_at')->update([
                                'assignment_id'=>null,'rider_id'=>null,'external'=>false,'updated_at'=>now(),
                            ]),409);
                    }
                    $next = 'released';
                    break;
                case 'authorize_return':
                    if (self::direct($job) && RiderFare::find($s->id)?->reported_at) {
                        abort_unless(!empty($input['collection_resolved']) && mb_strlen($note) >= 5,422,
                            'Reconcile the reported rider payment and record the outcome before authorizing a return.');
                        $evidence['evidence_note'] = $note;
                    }
                    abort_unless($case->custodian, 409);
                    $changes['open_assignment'] = $job->id;
                    $changes['status'] = 'return_authorized';
                    break;
                case 'witness_tender':
                    abort_unless($case->custodian && mb_strlen($note) >= 5,422);
                    $evidence = self::physicalCount($s,$job,$input,false) + ['evidence_note'=>$note];
                    $changes['open_assignment'] = $job->id;
                    $changes['status'] = 'tendered';
                    $changes['decision_note'] = $note;
                    break;
                case 'receive_return':
                    $tender = DB::table('mobile_dispatch_events')->where('assignment_id',$job->id)
                        ->where('revision','<=',$job->revision)->whereIn('action',['tender','witness_tender'])
                        ->latest('revision')->first();
                    abort_unless($tender,409);
                    $witness = $tender->action === 'witness_tender';
                    abort_if($witness && $tender->user_id == $actor->id,403,'Independent branch receiver required.');
                    $expected = BranchCount::expected($s->id,true);
                    if ($witness || config('mobile_operations.piece_checks') || $expected > 1
                        || BranchCount::requiresOpening($s,(object)['state'=>'returned'],true) || array_key_exists('counted',$input)) {
                        $evidence = self::physicalCount($s,$job,$input,true);
                        if ($evidence['counted_pieces'] !== $evidence['expected_pieces']) {
                            abort_unless(mb_strlen($note) >= 5,422,'Explain the count discrepancy.');
                            $eventAction = 'return_count_mismatch';
                            $changes['open_assignment'] = $job->id;
                            $changes['status'] = 'tendered';
                            $changes['decision_note'] = $note;
                            $evidence['evidence_note'] = $note;
                            break;
                        }
                    }
                    if ($note !== '') $evidence['evidence_note'] = $note;
                    $next = 'returned';
                    $log = ['shipment_id' => $shipment, 'created_by' => $actor->id];
                    ShipmentLog::create($log + ['from' => $s->status_id, 'to' => Shipment::IN_STOCK_STATUS]);
                    ClientShipmentLog::create($log + ['from' => $s->client_status, 'to' => Shipment::CLIENT_STATUS_RETURNED_STOCK]);
                    $s->status_id = Shipment::IN_STOCK_STATUS;
                    $s->client_status = Shipment::CLIENT_STATUS_RETURNED_STOCK;
                    $s->revision = $job->shipment_revision = (int) $s->revision + 1;
                    $s->saveOrFail();
                    break;
                default:
                    abort(422);
            }
            DB::table('mobile_delivery_incidents')->where('id', $case->id)->update($changes);
            return $this->record($job, 'dispatch', $actor->id, $eventAction, $next, null, $evidence);
        }, 3);
    }
}
