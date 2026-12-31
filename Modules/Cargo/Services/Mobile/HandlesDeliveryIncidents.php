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
    public static function issues(string $state, string $role): array
    {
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

    public static function custodian(string $state): ?string
    {
        return match ($state) {
            'collected', 'handover' => 'agent',
            'in_transit', 'awaiting_customer' => 'driver',
            default => null,
        };
    }

    public function incident(Operator $operator, int $id, array $input): object
    {
        abort_unless(DB::transactionLevel() > 0 && StagingDeviceGrant::enabled(), 404);
        $role = $operator->grant->app;
        $user = $operator->user->id;
        $job = DB::table('mobile_assignments')->where($role.'_grant', $operator->grant->id)
            ->where('branch_id', $operator->grant->branch_id)->lockForUpdate()->find($id);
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
            abort_if($open || !in_array($input['issue'], self::issues($job->state, $role), true), 409);
        }
        $event = $this->record($job, $role, $user, $action, $job->state);
        if (!$tender) {
            DB::table('mobile_delivery_incidents')->insert([
                'assignment_id' => $id, 'open_assignment' => $id, 'issue' => $input['issue'],
                'custodian' => self::custodian($job->state), 'report_event' => $event->id,
                'status' => 'review', 'review_by' => now()->addMinutes(config('mobile_operations.incident_minutes', 30)),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('mobile_service_stops')->where('assignment_id', $id)->delete();
        }
        return $event;
    }

    public function reviewIncident(User $actor, int $shipment, array $input): object
    {
        abort_unless(StagingDeviceGrant::enabled() && !app(ImpersonationService::class)->isActive(), 403);
        return DB::transaction(function () use ($actor, $shipment, $input) {
            $job = DB::table('mobile_assignments')->where('shipment_id', $shipment)
                ->lockForUpdate()->find($input['assignment']);
            abort_unless($job, 404);
            $decision = $input['decision'];
            $s = Shipment::lockForUpdate()->findOrFail($shipment);
            abort_unless(app(ShipmentDispatchService::class)->canManage($actor, $s), 403);
            $operators = DB::table('mobile_access_events')->whereIn('id', [$job->agent_grant, $job->driver_grant]);
            abort_if($actor->id == $job->customer_id || $operators->where('user_id', $actor->id)->exists(), 403);
            if ($decision === 'receive_return') self::scan($s, $input['reference']);
            $prior = DB::table('mobile_dispatch_events')->where('assignment_id', $job->id)
                ->where('revision', $input['revision'] + 1)->where('actor', 'dispatch')->where('user_id', $actor->id)
                ->where('action', $decision)->first();
            if ($prior) return $prior;
            abort_unless($job->active_shipment && $job->revision == $input['revision'], 409);
            $s = $this->lockShipment($job, $decision === 'resume');
            $case = DB::table('mobile_delivery_incidents')->where('open_assignment', $job->id)->lockForUpdate()->first();
            abort_unless($case && $case->status === ($decision === 'receive_return' ? 'tendered' : 'review'), 409);
            $next = $job->state;
            $changes = ['updated_at' => now(), 'status' => $decision, 'open_assignment' => null];
            if ($decision !== 'receive_return') $changes['decision_note'] = $input['note'];
            switch ($decision) {
                case 'resume':
                    // Re-present a disputed parcel before inviting another confirmation.
                    if ($next === 'handover') $next = 'collected';
                    if ($next === 'awaiting_customer') $next = 'in_transit';
                    break;
                case 'reassign':
                    abort_unless($job->state === 'assigned' && !$case->custodian, 409);
                    $next = 'released';
                    break;
                case 'authorize_return':
                    abort_unless($case->custodian, 409);
                    $changes['open_assignment'] = $job->id;
                    $changes['status'] = 'return_authorized';
                    break;
                case 'receive_return':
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
            return $this->record($job, 'dispatch', $actor->id, $decision, $next);
        }, 3);
    }
}
