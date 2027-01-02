<?php

namespace Modules\Cargo\Services\Mobile;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Cargo\Entities\{Branch, Shipment};

final class Workboard
{
    /** No destination, name or phone in the offer, activity or notification feed. */
    public function active(Operator $operator)
    {
        $g = $operator->grant;
        $query = Dispatch::eligible(false,true)->join('mobile_assignments as a', 'a.active_shipment', '=', 'shipments.id')
            ->leftJoin('mobile_delivery_incidents as incident', 'incident.open_assignment', '=', 'a.id')
            ->join('shipment_dispatch_entries as queue', 'queue.id', '=', 'a.dispatch_id')
            ->join('clients as c', 'c.id', '=', 'a.client_id')
            ->whereColumn('queue.shipment_id', 'shipments.id')
            ->whereColumn('shipments.client_id', 'a.client_id')->whereColumn('c.user_id', 'a.customer_id')
            ->where('c.is_archived', 0)->whereColumn('shipments.revision', 'a.shipment_revision')
            ->where(fn ($q) => Dispatch::captainMatches($q,'shipments'))
            ->whereColumn('shipments.branch_id','a.branch_id')
            ->where(fn ($q) => Dispatch::assignedTo($q,$g,'a.'))
            ->where(fn ($q) => $q->whereNull('a.expires_at')->orWhere('a.expires_at', '>', now()))
            ->where(function ($q) {
                $transit = ['in_transit', 'awaiting_customer'];
                $q->where(fn ($q) => $q->whereIn('a.state', $transit)->where('shipments.status_id', Shipment::RECIVED_STATUS))
                    ->orWhere(fn ($q) => $q->whereNotIn('a.state', $transit)->whereIn('shipments.status_id', [
                        Shipment::APPROVED_STATUS, Shipment::PENDING_STATUS, Shipment::IN_STOCK_STATUS, Shipment::CAPTAIN_ASSIGNED_STATUS,
                    ]));
            });
        if ($g->app === 'driver') {
            $query->where('shipments.captain_id', $g->profile_id)->where('a.state', '!=', 'agent_offer');
        }
        return $query->select('shipments.id', 'shipments.status_id', 'shipments.code', 'shipments.barcode',
            'shipments.client_address', 'shipments.reciver_address', 'a.driver_id', 'a.driver_grant', 'a.id as assignment', 'a.state', 'a.revision as version', 'a.position', 'a.expires_at',
            'incident.status as incident_status', 'incident.id as incident_id', 'incident.review_by as incident_due')
            ->selectSub(DB::table('mobile_incident_ownership')->whereColumn('incident_id', 'incident.id')
                ->latest('id')->limit(1)->select('owner_id'), 'incident_owner');
    }

    private function events(Operator $operator)
    {
        $g = $operator->grant;
        return DB::table('mobile_dispatch_events as e')->join('mobile_assignments as a', 'e.assignment_id', '=', 'a.id')
            ->where(fn ($q) => Dispatch::assignedTo($q,$g,'a.'))
            ->when($g->app === 'driver', fn ($q) => $q->where('e.state', '!=', 'agent_offer')->where('e.revision', '>', 1));
    }

    public static function receipt(object $e): array
    {
        return ['id' => (int) $e->id, 'assignmentId' => (int) $e->assignment_id, 'revision' => (int) $e->revision,
            'receipt' => $e->receipt, 'actor' => $e->actor, 'action' => $e->action, 'state' => $e->state,
            'occurredAt' => Carbon::parse($e->created_at)->toIso8601String()];
    }

    public function activity(Operator $operator, int $after): array
    {
        $items = $this->events($operator)
            ->leftJoin('mobile_activity_reads as r', fn ($join) => $join->on('r.event_id', '=', 'e.id')
                ->where('r.grant_id', $operator->grant->id))
            ->where('e.id', '>', $after)->orderBy('e.id')->limit(51)->get(['e.*', 'r.read_at']);
        $events = $items->take(50)->map(fn ($e) => self::receipt($e) + [
            'notification' => $e->actor !== $operator->grant->app && !$e->read_at,
            'readAt' => $e->read_at ? Carbon::parse($e->read_at)->utc()->toIso8601String() : null,
        ]);
        return ['events' => $events, 'nextAfter' => $events->last()['id'] ?? $after, 'hasMore' => $items->count() > 50];
    }

    public function acknowledge(Operator $operator, array $receipts): array
    {
        // Operator::session locks this user and resolves the current access grant.
        // Never mark an entire cursor range, which may contain undisplayed messages.
        $events = $this->events($operator)->where('e.actor', '!=', $operator->grant->app)
            ->whereIn('e.receipt', $receipts)->orderBy('e.id')->pluck('e.id', 'e.receipt');
        abort_unless($events->count() === count($receipts), 404);
        $grant = $operator->grant->id;
        $existing = DB::table('mobile_activity_reads')->where('grant_id', $grant)
            ->whereIn('event_id', $events->values())->lockForUpdate()->pluck('event_id');
        $now = now();
        $new = $events->values()->diff($existing)->map(fn ($id) => [
            'grant_id' => $grant, 'event_id' => $id, 'read_at' => $now,
        ]);
        if ($new->isNotEmpty()) DB::table('mobile_activity_reads')->insert($new->values()->all());
        return ['receipts' => $events->keys()->all()];
    }

    public function dashboard(Operator $operator): array
    {
        $g = $operator->grant;
        $branch = Branch::findOrFail($g->branch_id);
        $contacts = config('mobile_operations.branches.'.$branch->id);
        $vehicle = $g->app === 'driver' ? config('mobile_operations.vehicles.'.$g->profile_id) : null;
        $states = $this->active($operator)->reorder()->toBase()->select('a.state')
            ->selectRaw('count(*) as total')->groupBy('a.state')->pluck('total', 'state');
        $count = function ($since) use ($operator) {
            $events = $this->events($operator)->where('e.created_at', '>=', $since)
                ->groupBy('e.action')->select('e.action')->selectRaw('count(*) as total')->pluck('total', 'action');
            return ['collected' => (int) ($events['collect'] ?? 0), 'handovers' => (int) ($events['receive'] ?? 0),
                'delivered' => (int) ($events['confirm'] ?? 0)];
        };
        return [
            'role' => $g->app, 'userId' => $operator->user->id, 'displayName' => $operator->user->name,
            'branch' => ['id' => $branch->id, 'name' => $branch->name],
            'vehicle' => is_array($vehicle) && ($vehicle['branchId'] ?? null) == $branch->id
                ? array_intersect_key($vehicle, array_flip(['registration', 'type'])) : null,
            'support' => $contacts['support'] ?? null, 'emergency' => $contacts['emergency'] ?? null,
            'float' => (new OperatorWallet($operator))->summary(),
            'availability' => $operator->availability(), 'offers' => (int) ($states[$g->app.'_offer'] ?? 0),
            'active' => (int) $states->except(['agent_offer', 'driver_offer'])->sum(),
            'today' => $count(now()->startOfDay()), 'week' => $count(now()->startOfWeek(Carbon::MONDAY)),
            'timezone' => config('app.timezone'), 'serverTime' => now()->toIso8601String(),
        ];
    }

    public function item(Operator $operator, Shipment $s, array $quotes = [], array $payments = []): array
    {
        $driver = $operator->grant->app === 'driver' || (Dispatch::direct($s) && in_array($s->state,['in_transit','awaiting_customer'],true));
        $accepted = $s->state !== $operator->grant->app.'_offer';
        $deadline = $accepted && $s->incident_id ? Carbon::parse($s->incident_due) : null;
        $destination = $driver ? $s->reciver_address : $s->client_address;
        return [
            'id' => (int) $s->assignment, 'revision' => (int) $s->version, 'state' => $s->state,
            ...(Dispatch::direct($s) ? ['deliveryMode'=>'direct_rider'] : []),
            'actions' => app()->environment('production') ? [] : Dispatch::actions($s, $operator->grant->app),
            ...(isset($payments[$s->assignment]) ? ['payment'=>$payments[$s->assignment]] : []),
            'floatQuote' => $accepted ? null : ($quotes[$s->id] ?? null),
            'expiresAt' => $s->expires_at ? Carbon::parse($s->expires_at)->toIso8601String() : null,
            'shipmentId' => (int) $s->id, 'status_id' => (int) $s->status_id,
            'code' => $accepted ? $s->code : null, 'position' => (int) $s->position,
            'pieceCountRequired' => $accepted && (bool) config('mobile_operations.piece_checks'),
            'packages' => $accepted ? $s->packages->map(fn ($package) => [
                'quantity' => BranchCount::sumPieces([$package->pivot->qty]), 'weight' => $package->pivot->weight,
            ]) : null,
            'stop' => $accepted && $destination && !in_array(strtolower(trim($destination)), ['not provided', '-'], true) ? [
                'kind' => $driver ? 'delivery' : 'collection', 'address' => $destination,
                'navigationVerified' => false,
            ] : null,
            'custodian' => Dispatch::custodian($s->state,Dispatch::direct($s)),
            'incidentStatus' => $s->incident_status,
            'incidentReview' => $deadline ? [
                'id' => (int) $s->incident_id,
                'reviewBy' => $deadline->utc()->toIso8601String(),
                'overdue' => $deadline->lte(now()),
                'claimed' => $s->incident_owner !== null,
            ] : null,
            'reportableIssues' => $s->incident_status ? [] : Dispatch::issues($s->state, $operator->grant->app,Dispatch::direct($s)),
            'canTenderReturn' => $s->incident_status === 'return_authorized'
                && Dispatch::custodian($s->state,Dispatch::direct($s)) === $operator->grant->app,
        ];
    }
}
