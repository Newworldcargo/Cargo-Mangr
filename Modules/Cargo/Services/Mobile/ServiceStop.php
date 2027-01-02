<?php

namespace Modules\Cargo\Services\Mobile;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\CustomerPortalApi\Services\BookingServiceArea;
use Modules\Users\Services\MobileAccess;

/** A short-lived selection for location and directions. It never advances custody. */
final class ServiceStop
{
    public function __construct(private Workboard $board)
    {
    }

    private function selectable(Operator $operator)
    {
        return $this->board->active($operator)->where(function ($q) use ($operator) {
            if ($operator->grant->app === 'driver') {
                $q->where('a.state','in_transit');
            } else {
                $q->where('a.state','assigned')->orWhere(fn ($r) => $r->where('a.state','in_transit')
                    ->whereNull('a.driver_grant')->whereNull('a.driver_id'));
            }
        });
    }

    private function selected(Operator $operator): ?object
    {
        $stop = DB::table('mobile_service_stops')->where('user_id', $operator->user->id)
            ->where('expires_at', '>', now())->first();
        if (!$stop) return null;
        // Operator::session/current already resolved the active grant on this request.
        $owner = $operator;
        if ($stop->role !== $operator->grant->app) {
            if (app(MobileAccess::class)->version($operator->user, $stop->role) != $stop->grant_id) return null;
            $owner = Operator::current($operator->user->id, $stop->role);
        }
        if ($owner->grant->id != $stop->grant_id) return null;
        $device = DB::table('staging_mobile_grants')->where('device_hash', $stop->device_hash)
            ->where('user_id', $stop->user_id)->where('role', $stop->role)->where('access_version', $stop->grant_id)
            ->where('password_binding', hash('sha256', $operator->user->password))->exists();
        if (!$device) return null;
        $job = $this->selectable($owner)->where('a.id', $stop->assignment_id)
            ->where('a.revision', $stop->revision)
            ->where('a.position', $stop->position)->first();
        if (!$job) return null;
        $stop->kind = $job->state === 'assigned' ? 'collection' : 'delivery';
        return $stop;
    }

    public function forJob(Operator $operator, object $job): object
    {
        $stop = $this->selected($operator);
        abort_unless($stop && $stop->assignment_id == $job->id && $stop->revision == $job->revision
            && $stop->grant_id == $operator->grant->id, 404);
        return $stop;
    }

    public function status(Operator $operator): array
    {
        $stop = $this->selected($operator);
        if (!$stop) return ['currentStop' => null, 'busy' => false];
        if ($stop->device_hash !== $operator->deviceHash) return ['currentStop' => null, 'busy' => true];

        $selection = [
            'sessionId' => $stop->session_id, 'assignmentId' => (int) $stop->assignment_id,
            'revision' => (int) $stop->revision, 'kind' => $stop->kind,
            'expiresAt' => Carbon::parse($stop->expires_at)->timestamp,
        ];
        if ($stop->kind === 'delivery' && $operator->grant->app === $stop->role) {
            $pin = $this->bookingPin($operator, $stop);
            if ($pin) $selection['bookingPin'] = $pin;
        }
        return ['busy' => false, 'currentStop' => $selection];
    }

    /** Customer-selected destination. Do not infer a coordinate from the address or branch. */
    private function bookingPin(Operator $operator, object $stop): ?array
    {
        $row = $this->board->active($operator)
            ->where('a.id', $stop->assignment_id)->where('a.revision', $stop->revision)
            ->where('a.state', 'in_transit')->whereNull('incident.open_assignment')
            ->where('shipments.booking_source', 'online_booking')
            ->join('online_booking_requests as b', function ($join) {
                $join->on('b.shipment_id', '=', 'shipments.id')->on('b.reference', '=', 'shipments.order_id')
                    ->on('b.client_id', '=', 'shipments.client_id')->on('b.branch_id', '=', 'shipments.branch_id');
            })
            ->where('b.status', 'accepted')->where('b.service', 'local')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('customer_portal_shipment_drafts as d')
                ->whereColumn('d.online_booking_id', 'b.id')->whereColumn('d.client_id', 'b.client_id')
                ->whereColumn('d.shipment_id', 'b.shipment_id')->where('d.status', 'submitted'))
            ->select('shipments.id', 'shipments.reciver_address', 'b.destination_address', 'b.payload')
            ->toBase()->first();
        if (!$row || !$row->reciver_address || $row->reciver_address !== $row->destination_address) return null;
        $payload = json_decode((string) $row->payload, true);
        $form = $payload['form'] ?? null;
        if (($payload['service'] ?? null) !== 'local' || ($form['destination'] ?? null) !== $row->reciver_address) return null;
        $lat = $form['destinationLatitude'] ?? null;
        $lng = $form['destinationLongitude'] ?? null;
        if (!app(BookingServiceArea::class)->contains('local', $lat, $lng)) return null;
        return ['shipmentId' => (int) $row->id, 'latitude' => (float) $lat, 'longitude' => (float) $lng];
    }

    /** Caller holds the user lock through Operator::session in a transaction. */
    public function start(Operator $operator, int $assignment, int $revision): array
    {
        $role = $operator->grant->app;
        $job = $this->board->active($operator)->where('a.id', $assignment)->lockForUpdate()->firstOrFail();
        abort_unless(!$job->incident_status && ($job->state === ($role === 'agent' ? 'assigned' : 'in_transit') || (Dispatch::direct($job) && $job->state === 'in_transit')) && $job->version == $revision, 409);
        $current = $this->status($operator);
        abort_if($current['busy'], 409, 'Finish the existing stop on the original device.');
        if ($current['currentStop']) {
            abort_unless($current['currentStop']['assignmentId'] === $assignment, 409, 'End the current stop first.');
            return $current;
        }
        // A custody transition invalidates the previous revision without making
        // collection or presentation depend on the location subsystem.
        DB::table('mobile_service_stops')->where('assignment_id', $assignment)
            ->where('revision', '!=', $revision)->delete();
        DB::table('mobile_service_stops')->updateOrInsert(['user_id' => $operator->user->id], [
            'session_id' => (string) Str::uuid(), 'assignment_id' => $assignment, 'revision' => $revision,
            'role' => $role, 'grant_id' => $operator->grant->id, 'position' => $job->position,
            'device_hash' => $operator->deviceHash, 'expires_at' => now()->addMinutes(30),
        ]);
        return $this->status($operator);
    }

    public function end(Operator $operator, string $session): array
    {
        DB::table('mobile_service_stops')->where('user_id', $operator->user->id)
            ->where('device_hash', $operator->deviceHash)->where('session_id', $session)->delete();
        return $this->status($operator);
    }
}
