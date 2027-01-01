<?php

namespace Modules\Cargo\Services\Mobile;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Cargo\Entities\Shipment;
use Modules\Cargo\Services\{BranchAccessService, ShipmentDispatchService};
use Modules\CustomerPortalApi\Services\Portal\StagingDeviceGrant;
use Modules\Users\Services\ImpersonationService;

final class BranchCount
{
    public static function expected(int $shipment, bool $lock = false): ?int
    {
        $rows = DB::table('package_shipment')->where('shipment_id', $shipment)
            ->when($lock, fn ($q) => $q->lockForUpdate())->pluck('qty');
        return self::sumPieces($rows);
    }

    public static function sumPieces(iterable $rows): ?int
    {
        $total = 0;
        foreach ($rows as $qty) {
            if (!is_numeric($qty) || $qty < 1 || floor($qty) != $qty || $qty + $total > 2147483647) {
                return null;
            }
            $total += (int) $qty;
        }
        return $total ?: null;
    }

    public static function checkOffer(Shipment $shipment, ?int $assignment): void
    {
        if (!$assignment) return;
        $last = DB::table('mobile_branch_counts')->where('assignment_id', $assignment)
            ->latest('id')->lockForUpdate()->first();
        if (!$last) {
            $job = DB::table('mobile_assignments')->find($assignment);
            abort_if(self::requiresOpening($shipment, $job, true), 409, 'BRANCH_COUNT_PENDING');
            return;
        }
        abort_unless($last->state === 'signed' && $last->branch_id == $shipment->branch_id
            && $last->expected == self::expected($shipment->id, true), 409, 'BRANCH_COUNT_PENDING');
    }

    public static function requiresOpening(Shipment $shipment, ?object $job, bool $lock = false): bool
    {
        if (!$job || $job->state !== 'returned') return false;
        $rows = DB::table('package_shipment')->where('shipment_id', $shipment->id)
            ->when($lock, fn ($q) => $q->lockForUpdate())->pluck('qty');
        $expected = self::sumPieces($rows);
        return $rows->isNotEmpty() && ($expected === null || $expected > 1);
    }

    public static function queue()
    {
        $recorded = DB::table('mobile_branch_counts as h')
            ->join('mobile_assignments as a', 'a.id', '=', 'h.assignment_id')
            ->join('shipments as s', 's.id', '=', 'a.shipment_id')
            ->whereColumn('h.branch_id', 's.branch_id')->whereColumn('a.client_id', 's.client_id')
            ->where('a.state', 'returned')->where('h.state', '!=', 'signed')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('mobile_branch_counts as later')
                ->whereColumn('later.assignment_id', 'h.assignment_id')->whereColumn('later.id', '>', 'h.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('mobile_assignments as newer')
                ->whereColumn('newer.shipment_id', 's.id')->whereColumn('newer.id', '>', 'a.id'))
            ->select(['s.id as shipment_id', 's.branch_id', 'h.state', 'h.created_at as started']);
        // SQLite builds without optional math functions can truncate positive counts instead.
        $wholeQty = DB::connection()->getDriverName() === 'sqlite' ? 'CAST(p.qty AS INTEGER)' : 'FLOOR(p.qty)';
        $missing = DB::table('mobile_assignments as a')->join('shipments as s','s.id','=','a.shipment_id')
            ->where('a.state','returned')->whereNull('a.active_shipment')
            ->whereColumn('a.branch_id','s.branch_id')->whereColumn('a.client_id','s.client_id')
            ->whereColumn('a.shipment_revision','s.revision')->where('s.status_id',Shipment::IN_STOCK_STATUS)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('mobile_branch_counts as h')->whereColumn('h.assignment_id','a.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('mobile_assignments as newer')
                ->whereColumn('newer.shipment_id','a.shipment_id')->whereColumn('newer.id','>','a.id'))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('package_shipment as p')->whereColumn('p.shipment_id','s.id')
                ->groupBy('p.shipment_id')->havingRaw('SUM(p.qty) > 1 OR SUM(CASE WHEN p.qty IS NULL OR p.qty < 1 OR p.qty <> ' . $wholeQty . ' THEN 1 ELSE 0 END) > 0'))
            ->selectRaw("s.id as shipment_id, s.branch_id, 'open_required' as state, a.updated_at as started");
        return DB::query()->fromSub($recorded->unionAll($missing), 'pending_counts');
    }

    private static function next(?object $last): string
    {
        return match ($last?->state) {
            null => 'open',
            'open', 'signed' => 'close',
            'pending' => 'accept',
            'accepted' => 'sign',
            'discrepancy' => $last->operation,
        };
    }

    private static function permitted(User $actor, string $next, int $holder, int $sender): bool
    {
        return match ($next) {
            'open', 'close' => $actor->id == $holder,
            'accept' => $actor->id != $holder,
            'sign' => $actor->id != $holder && $actor->id != $sender
                && (app(BranchAccessService::class)->isTopAdmin($actor) || $actor->can('manage-shipments')),
        };
    }

    // Only a completed physical return establishes local branch custody.
    public static function context(User $actor, Shipment $item, ?object $job, bool $lock = false): ?array
    {
        if (!$job || $job->state !== 'returned' || $job->active_shipment !== null
            || $item->status_id != Shipment::IN_STOCK_STATUS || $job->shipment_id != $item->id
            || $item->branch_id != $job->branch_id || $item->client_id != $job->client_id
            || $item->revision != $job->shipment_revision) return null;

        $receiver = DB::table('mobile_dispatch_events')->where('assignment_id', $job->id)
            ->where('revision', $job->revision)->where('action', 'receive_return')
            ->where('state', 'returned')->where('actor', 'dispatch')->value('user_id');
        if (!$receiver) return null;
        $last = DB::table('mobile_branch_counts')->where('assignment_id', $job->id)
            ->latest('id')->when($lock, fn ($q) => $q->lockForUpdate())->first();
        $holder = (int) ($last->holder_id ?? $receiver);
        $sender = (int) ($last->sender_id ?? $receiver);
        $expected = self::expected($item->id, $lock);
        $next = self::next($last);
        $independent = Dispatch::independentReviewer($actor, $job);
        $allowed = $independent && self::permitted($actor, $next, $holder, $sender);
        $history = !$lock && $independent ? DB::table('mobile_branch_counts')->where('assignment_id', $job->id)
            ->latest('id')->limit(20)->get() : collect();
        return compact('last', 'holder', 'sender', 'expected', 'next', 'allowed', 'history');
    }

    public static function record(User $actor, int $shipment, array $input): string
    {
        abort_unless(StagingDeviceGrant::enabled() && !app(ImpersonationService::class)->isActive(), 403);
        return DB::transaction(function () use ($actor, $shipment, $input) {
            $item = Shipment::lockForUpdate()->findOrFail($shipment);
            abort_unless(app(ShipmentDispatchService::class)->canManage($actor, $item), 403);
            $job = DB::table('mobile_assignments')->where('shipment_id', $shipment)->latest('id')->lockForUpdate()->first();
            abort_unless($job && $job->id == $input['assignment'], 409);
            $context = self::context($actor, $item, $job, true);
            abort_unless($context, 409);
            $last = $context['last'];
            $next = $context['next'];
            abort_unless(($last->id ?? 0) == $input['version'] && $input['operation'] === $next, 409);
            abort_unless($context['allowed'], 403);
            Dispatch::scan($item, $input['reference']);
            $expected = $context['expected'];
            abort_unless($expected && (!$last || $last->expected == $expected), 409);
            $counted = (int) $input['counted'];
            $note = trim($input['note'] ?? '');
            $rack = strtoupper(trim($input['rack']));
            $shift = trim($input['shift']);
            if ($next === 'close' || $next === 'sign') {
                abort_unless($shift === $last->shift, 409);
            }
            if ($next === 'accept') abort_if($shift === $last->shift, 422);
            $mismatch = $counted !== $expected || ($last && $next !== 'open' && $rack !== $last->rack);
            if ($mismatch || $last?->state === 'discrepancy' || $next === 'sign') {
                abort_unless(mb_strlen($note) >= 5, 422, 'Explain the discrepancy, recount or sign-off.');
            }
            $state = $mismatch ? 'discrepancy' : match ($next) {
                'open' => 'open', 'close' => 'pending', 'accept' => 'accepted', 'sign' => 'signed',
            };
            DB::table('mobile_branch_counts')->insert([
                'assignment_id'=>$job->id, 'previous_id'=>$last->id ?? 0, 'branch_id'=>$job->branch_id,
                'actor_id'=>$actor->id, 'holder_id'=>$state === 'accepted' ? $actor->id : $context['holder'],
                'sender_id'=>$next === 'close' ? $context['holder'] : $context['sender'],
                'operation'=>$next, 'state'=>$state,
                'shift'=>$mismatch && $last ? $last->shift : $shift,
                'rack'=>$next === 'open' ? $rack : $last->rack,
                'observed_rack'=>$rack, 'observed_shift'=>$shift,
                'expected'=>$expected, 'counted'=>$counted, 'note'=>$note ?: null, 'created_at'=>now(),
            ]);
            return $state;
        }, 3);
    }
}
