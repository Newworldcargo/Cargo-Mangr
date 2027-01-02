<?php

namespace Modules\Cargo\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Cargo\Services\Mobile\{BranchCount, Conversation, DeliveryMatching, Dispatch, LocalDeliveryBill};
use Modules\CustomerPortalApi\Services\Portal\StagingDeviceGrant;
use Modules\Users\Services\ImpersonationService;
use Illuminate\Routing\Controller;
use Modules\Cargo\Entities\Driver;
use Modules\Cargo\Entities\Shipment;
use Modules\Cargo\Entities\ShipmentDispatchEntry;
use Modules\Cargo\Services\BranchAccessService;
use Modules\Cargo\Services\ShipmentDispatchService;

class DispatchController extends Controller
{
    public function index(Request $request, ShipmentDispatchService $service, BranchAccessService $branches)
    {
        abort_unless($service->canView($request->user()), 403);
        $mobileEnabled = StagingDeviceGrant::enabled() && !app(ImpersonationService::class)->isActive();
        if ($request->has('mobile')) {
            abort_unless($mobileEnabled,404);
            $id = $request->validate(['mobile'=>'required|integer|min:1'])['mobile'];
            $item = ShipmentDispatchEntry::where('shipment_id',$id)->firstOrFail()->shipment;
            abort_unless($item && $service->canManage($request->user(),$item),403);
            $booking = LocalDeliveryBill::booking($item);
            $bill = \App\Models\Transxn::where('shipment_id',$id)->where('status','!=','voided_duplicate')->latest('id')->first();
            $canIssue = $booking && !$bill && !$item->paid && $service->eligible($item)
                && !$item->mission_id && !$item->consignment_id && !$item->is_flagged && $item->status_id != Shipment::RECIVED_STATUS
                && LocalDeliveryBill::portalDraft($item,$booking)
                && $booking->currency === 'ZMW' && LocalDeliveryBill::canIssue($request->user(),$item);
            $cleared = LocalDeliveryBill::cleared($item);
            $job = DB::table('mobile_assignments')->where('shipment_id',$id)->latest('id')->first();
            $threads = app(Conversation::class)->threads($id);
            $selection = $request->validate(['thread'=>'sometimes|integer|min:1', 'after'=>'sometimes|integer|min:0']);
            $thread = $selection['thread'] ?? $threads->first();
            $chat = $thread ? app(Conversation::class)->staff($request->user(), $id, $thread, $selection) : null;
            $incident = $job ? DB::table('mobile_delivery_incidents')->where('open_assignment', $job->id)->first() : null;
            $canReviewIncident = $incident && Dispatch::independentReviewer($request->user(), $job);
            $ownership = $canReviewIncident ? DB::table('mobile_incident_ownership as h')
                ->leftJoin('users as u', 'u.id', '=', 'h.actor_id')
                ->where('h.incident_id', $incident->id)->orderByDesc('h.id')
                ->limit(10)->get(['h.*', 'u.name as actor_name']) : collect();
            $earnings = $job && $branches->isTopAdmin($request->user())
                ? DB::table('operator_work_terms')->where('assignment_id',$job->id)->orderBy('role')->get()
                : collect();
            $events = $job ? DB::table('mobile_dispatch_events')->where('assignment_id',$job->id)->orderBy('revision')->get() : [];
            $active = $job && $job->active_shipment && !Dispatch::expired($job);
            $count = BranchCount::context($request->user(), $item, $job);
            $countCleared = !((!$count || !$count['last']) && BranchCount::requiresOpening($item,$job)) && (!$count || !$count['last'] || ($count['last']->state === 'signed'
                && $count['last']->expected == $count['expected']));
            $canOpenStaffReview = $active && !$incident && in_array($job->state,['assigned','collected','handover','in_transit','awaiting_customer'],true)
                && Dispatch::independentReviewer($request->user(),$job);
            $countExpected = $incident ? BranchCount::expected($item->id) : null;
            $lastTender = $incident && $incident->status === 'tendered' ? DB::table('mobile_dispatch_events')
                ->where('assignment_id',$job->id)->whereIn('action',['tender','witness_tender'])->latest('revision')->first() : null;
            $witnessActor = $lastTender?->action === 'witness_tender' ? $lastTender->user_id : null;
            $canOffer = $countCleared && !$active && $cleared && $item->captain && $service->eligible($item)
                && $item->status_id != Shipment::RECIVED_STATUS && Dispatch::eligible()->whereKey($id)->exists();
            $agents = $canOffer ? DB::table('mobile_access_events as g')->join('users as u','u.id','=','g.user_id')
                ->whereIn('g.id',DB::table('mobile_access_events')->where('app','agent')->selectRaw('MAX(id)')->groupBy('user_id'))
                ->where('g.branch_id',$item->branch_id)->where('g.granted',true)->where('u.verified',true)
                ->where('u.id','!=',$item->captain->user_id)->orderBy('u.name')->get(['u.name','u.id']) : [];
            $search = DeliveryMatching::enabled($item->branch_id)
                ? DB::table('mobile_match_requests')->where('active_shipment',$id)
                    ->where(fn ($q) => $q->where('state','awaiting_payment')->orWhere('expires_at','>',now()))->first() : null;
            return response()->view('cargo::adminLte.pages.dispatch.mobile',compact('search','item','booking','bill','canIssue',
                'chat','threads','incident','ownership','canReviewIncident','canOpenStaffReview','countExpected','witnessActor','cleared','job','count','events','earnings','active','canOffer','agents'))->header('Cache-Control','private, no-store');
        }
        $data = $request->validate(['search' => ['nullable', 'string', 'max:100'], 'assignment' => ['nullable', $mobileEnabled ? 'in:all,assigned,unassigned,incidents,late_incidents,support,overdue,handovers' : 'in:all,assigned,unassigned']]);
        $staff = $request->user();
        $top = $branches->isTopAdmin($staff);
        $incidents = null;
        $lateIncidents = 0;
        $support = null;
        $overdue = 0;
        $filter = $data['assignment'] ?? 'all';
        if ($mobileEnabled && ($top || ($staff->can('manage-dispatch') && !in_array((int) $staff->role, [4,5], true)))) {
            $incidents = DB::table('mobile_delivery_incidents as i')
                ->join('mobile_assignments as a', 'a.id', '=', 'i.open_assignment')
                ->join('shipments as s', 's.id', '=', 'a.active_shipment')
                ->join('shipment_dispatch_entries as queue', 'queue.id', '=', 'a.dispatch_id')
                ->whereColumn('queue.shipment_id', 's.id')->whereColumn('a.shipment_id', 's.id')
                ->whereColumn('a.branch_id', 's.branch_id')->whereColumn('a.client_id', 's.client_id');
            $support = DB::table('mobile_support_reviews as r')
                ->join('mobile_assignments as a','a.id','=','r.open_assignment')
                ->join('shipments as s','s.id','=','a.shipment_id')
                ->join('clients as c','c.id','=','a.client_id')
                ->join('shipment_dispatch_entries as queue','queue.shipment_id','=','s.id')
                ->whereColumn('a.branch_id','s.branch_id')->whereColumn('a.client_id','s.client_id')
                ->whereColumn('c.user_id','a.customer_id')->where('c.is_archived',0);
            if (!$top) {
                $allowed = $branches->branchIdsFor($staff)->intersect($branches->shipmentBranchIdsFor($staff));
                $support->whereIn('s.branch_id', $allowed);
                $incidents->whereIn('s.branch_id', $allowed);
            }
            $lateIncidents = (clone $incidents)->where('i.review_by', '<=', now())->count();
            $overdue = (clone $support)->where('r.review_by','<=',now())->count();
        }
        $canReviewSupport = $support !== null;
        $supportFilter = in_array($filter, ['support','overdue'], true);
        abort_if($supportFilter && !$support, 403);
        abort_if($filter === 'late_incidents' && !$incidents, 403);
        $entries = ShipmentDispatchEntry::with(['shipment.branch', 'shipment.captain'])
            ->whereHas('shipment', function ($query) use ($request, $branches, $data, $incidents) {
                if (!$branches->isTopAdmin($request->user())) {
                    $query->whereIn('branch_id', $branches->branchIdsFor($request->user()));
                }
                if (!$incidents && ($data['assignment'] ?? '') === 'incidents') {
                    $query->whereIn('shipments.id', DB::table('mobile_delivery_incidents as i')
                        ->join('mobile_assignments as a', 'a.id', '=', 'i.open_assignment')->select('a.active_shipment'));
                }
                if ($search = trim($data['search'] ?? '')) {
                    $query->where(function ($q) use ($search) {
                        $q->where('code', 'like', '%' . $search . '%')->orWhere('reciver_name', 'like', '%' . $search . '%');
                    });
                }
                if (($data['assignment'] ?? '') === 'assigned') $query->whereNotNull('captain_id')->where('captain_id', '>', 0);
                if (($data['assignment'] ?? '') === 'unassigned') $query->where(fn ($q) => $q->whereNull('captain_id')->orWhere('captain_id', 0));
            });
        if ($filter === 'handovers') {
            abort_unless($canReviewSupport, 403);
            $queue = BranchCount::queue();
            if (!$top) $queue->whereIn('pending_counts.branch_id', $allowed);
            $entries->joinSub($queue, 'counts', 'counts.shipment_id', '=', 'shipment_dispatch_entries.shipment_id')
                ->select('shipment_dispatch_entries.*', 'counts.state as count_state')
                ->orderByRaw("CASE WHEN counts.state = 'discrepancy' THEN 0 ELSE 1 END")->orderBy('counts.started');
        }
        if ($incidents && in_array($filter, ['incidents', 'late_incidents'], true)) {
            $deadlines = (clone $incidents)->when($filter === 'late_incidents', fn ($q) => $q->where('i.review_by', '<=', now()))
                ->select(['a.dispatch_id', 'i.review_by']);
            $entries->joinSub($deadlines, 'incident_queue', 'incident_queue.dispatch_id', '=', 'shipment_dispatch_entries.id')
                ->select('shipment_dispatch_entries.*')->orderBy('incident_queue.review_by');
        }
        if ($supportFilter) {
            $deadlines = (clone $support)->when($filter === 'overdue', fn ($q) => $q->where('r.review_by','<=',now()))
                ->groupBy('a.shipment_id')->selectRaw('a.shipment_id, MIN(r.review_by) as due_at');
            $entries->joinSub($deadlines, 'support_queue', 'support_queue.shipment_id', '=', 'shipment_dispatch_entries.shipment_id')
                ->select('shipment_dispatch_entries.*')->orderBy('support_queue.due_at');
        }
        $entries = $entries->orderBy('created_at')->orderBy('id')->paginate(25)->withQueryString();
        $states = $reviews = $incidentOwners = collect();
        if ($mobileEnabled && $entries->count()) {
            if ($incidents) {
                $incidentOwners = $incidents->whereIn('a.shipment_id', $entries->pluck('shipment_id'))
                    ->select('a.shipment_id')->addSelect(['owner_id' => DB::table('mobile_incident_ownership')
                        ->whereColumn('incident_id', 'i.id')->latest('id')->limit(1)->select('owner_id')])
                    ->get()->keyBy('shipment_id');
            }
            if ($support) {
                $reviews = $support->whereIn('a.shipment_id', $entries->pluck('shipment_id'))->orderBy('r.review_by')
                    ->get(['a.shipment_id','r.open_assignment','r.review_by','r.owner_id'])->groupBy('shipment_id');
            }
            $states = DB::table('mobile_assignments')->whereIn('id',DB::table('mobile_assignments')
                ->whereIn('shipment_id',$entries->pluck('shipment_id'))->groupBy('shipment_id')->selectRaw('MAX(id)'))
                ->addSelect(['shipment_id','state','expires_at', 'review_by' => DB::table('mobile_delivery_incidents')
                    ->select('review_by')->whereColumn('open_assignment','mobile_assignments.id')])->get()->keyBy('shipment_id');
        }
        breadcrumb([['name' => __('cargo::view.dashboard'), 'path' => fr_route('admin.dashboard')], ['name' => 'Dispatch']]);
        return view('cargo::adminLte.pages.dispatch.index', compact('entries', 'service', 'mobileEnabled', 'states', 'reviews', 'overdue', 'canReviewSupport', 'lateIncidents', 'incidentOwners'));
    }

    public function drivers(Request $request, Shipment $shipment, ShipmentDispatchService $service)
    {
        abort_unless($service->canManage($request->user(), $shipment), 403);
        return response()->json(['drivers' => Driver::where('branch_id', $shipment->branch_id)
            ->where('is_archived', 0)->orderBy('name')->get(['id', 'name']),
            'currentDriver' => $shipment->captain?->name, 'missionAssigned' => (bool) $shipment->mission_id]);
    }

    public function store(Request $request, Shipment $shipment, ShipmentDispatchService $service)
    {
        abort_unless($service->canManage($request->user(), $shipment), 403);
        if ($request->has('mobile_action')) {
            abort_unless(StagingDeviceGrant::enabled() && !app(ImpersonationService::class)->isActive(),403);
            $action = $request->validate(['mobile_action'=>'required|in:bill,offer,match,queue_match,cancel_match,truck_preview,incident,ownership,conversation,branch_count'])['mobile_action'];
            if ($action === 'truck_preview') {
                $data = $request->validate(['revision'=>'required|integer|min:0','mass_g'=>'required|integer|between:1,100000000',
                    'scenario'=>'required|string|max:40']);
                try {
                    $legs = app(\Modules\Cargo\Services\Mobile\DeliveryMatching::class)->preview($request->user(),
                        $shipment,$data['revision'],$data['mass_g'],$data['scenario']);
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                    if ($request->expectsJson() || !in_array($e->getStatusCode(), [409,503], true)) throw $e;
                    return back()->withErrors(['truck'=>'Preview unavailable. Check the booking, load and service points, then refresh.']);
                }
                if ($request->expectsJson()) return response()->json(['legs'=>$legs])->header('Cache-Control','private, no-store');
                return redirect()->route('shipments.dispatch.index',['mobile'=>$shipment->id])
                    ->with('truck_preview',['shipment'=>$shipment->id,'scenario'=>$data['scenario'],'legs'=>$legs,'grams'=>$data['mass_g']]);
            }
            if ($action === 'cancel_match') {
                $data = $request->validate(['request_id'=>'required|integer|min:1']);
                app(DeliveryMatching::class)->cancel($request->user(),$shipment->id,$data['request_id']);
                return redirect()->route('shipments.dispatch.index',['mobile'=>$shipment->id])
                    ->with('dispatch_message','Automatic search cancelled.');
            }
            if ($action === 'match' || $action === 'queue_match') {
                $data = $request->validate(['revision'=>'required|integer|min:0','mass_g'=>'required|integer|between:1,100000000']);
                try {
                    if ($action === 'queue_match') {
                        app(DeliveryMatching::class)->queue($request->user(),$shipment->id,$data['revision'],$data['mass_g']);
                        return redirect()->route('shipments.dispatch.index',['mobile'=>$shipment->id])
                            ->with('dispatch_message','Search queued. Offers require verified payment and fresh check-ins.');
                    }
                    app(DeliveryMatching::class)->offer(
                        $request->user(), $shipment, $data['revision'], $data['mass_g']);
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                    if ($request->expectsJson() || !in_array($e->getStatusCode(), [409,503], true)) throw $e;
                    return back()->withErrors(['match'=>'No offer sent. Check the load, payment and team availability or dispatch manually.']);
                }
                return redirect()->route('shipments.dispatch.index',['mobile'=>$shipment->id])
                    ->with('dispatch_message','Offer sent. Waiting for acceptance.');
            }
            if ($action === 'conversation') {
                $input = $request->validate(['assignment' => 'required|integer|min:1'] + Conversation::rules(true));
                $receipt = DB::transaction(fn () => app(Conversation::class)->staff(
                    $request->user(), $shipment->id, $input['assignment'], $input), 3);
                return redirect()->route('shipments.dispatch.index', ['mobile'=>$shipment->id, 'thread'=>$input['assignment']])
                    ->with('dispatch_message', 'Conversation updated. Receipt '.$receipt['receipt']);
            }
            if ($action === 'branch_count') {
                $data = $request->validate([
                    'assignment'=>'required|integer|min:1', 'version'=>'required|integer|min:0',
                    'operation'=>'required|in:open,close,accept,sign',
                    'reference'=>'required|string|max:80', 'counted'=>'required|integer|min:0|max:2147483647',
                    'rack'=>['required','string','regex:~^[A-Za-z0-9][A-Za-z0-9_./-]{0,39}$~D'],
                    'shift'=>'required|string|max:50', 'note'=>'nullable|string|max:300',
                ]);
                try {
                    $state = BranchCount::record($request->user(), $shipment->id, $data);
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                    if ($request->expectsJson() || !in_array($e->getStatusCode(), [409,422], true)) throw $e;
                    return redirect()->route('shipments.dispatch.index', ['mobile'=>$shipment->id])
                        ->withErrors(['count'=>$e->getStatusCode() === 409
                            ? 'The shipment or count changed. Review the current record.'
                            : 'Check the parcel, shift and count. Include a reason for any discrepancy, recount or sign-off.']);
                }
                $message = $state === 'discrepancy' ? 'Discrepancy recorded. Recount before continuing.' : 'Branch count recorded.';
            } elseif ($action === 'ownership') {
                $data = $request->validate([
                    'assignment' => 'required|integer|min:1', 'revision' => 'required|integer|min:1',
                    'incident' => 'required|integer|min:1', 'version' => 'required|integer|min:0',
                    'operation' => 'required|in:claim,release,takeover',
                    'note' => 'required_unless:operation,claim|nullable|string|min:5|max:300',
                ]);
                app(Dispatch::class)->changeIncidentOwner($request->user(), $shipment->id, $data);
                $message = 'Incident reviewer updated.';
            } elseif ($action === 'incident') {
                $data = $request->validate([
                    'assignment' => 'required|integer|min:1', 'revision' => 'required|integer|min:1|max:2147483647',
                    'version' => 'sometimes|integer|min:0',
                    'collection_resolved' => 'sometimes|boolean',
                    'decision' => 'required|in:resume,reassign,authorize_return,receive_return,staff_report,witness_tender',
                    'note' => 'required_unless:decision,receive_return|nullable|string|min:5|max:300',
                    'reference' => 'required_if:decision,receive_return,witness_tender|string|max:80',
                    'counted' => 'sometimes|integer|min:0|max:2147483647',
                ]);
                $event = app(Dispatch::class)->reviewIncident($request->user(), $shipment->id, $data);
                $message = ($event->action === 'return_count_mismatch' ? 'Discrepancy recorded. Custody remains on hold. Receipt ' : 'Dispatch decision recorded. Receipt ').$event->receipt;
            } elseif ($action === 'bill') {
                $request->validate(['auto_dispatch'=>'sometimes|boolean']);
                $price = $request->validate(['price'=>['required','regex:/^[0-9]{1,7}(?:\.[0-9]{1,2})?$/D'],'confirm'=>'accepted'])['price'];
                LocalDeliveryBill::issue($request->user(),$shipment->id,
                    (int) \Modules\CustomerPortalApi\Services\PaymentAttemptGuard::minorUnits($price));
                $message = 'Invoice issued. The customer can pay in Bills.';
                // A failed search must never cause a successful invoice to be reissued.
                if ($request->boolean('auto_dispatch', true) && ($grams = DeliveryMatching::defaultLoad($shipment))) {
                    try {
                        app(DeliveryMatching::class)->queue($request->user(), $shipment->id, (int) $shipment->revision, $grams);
                        $message .= ' The search follows the invoice payment policy.';
                    } catch (\Throwable $error) {
                        if (!$error instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                            report($error);
                        }
                        $message .= ' Automatic search unavailable. Review the shipment in Dispatch.';
                    }
                }
            } else {
                $data = $request->validate(['agent'=>'required|integer|min:1','driver_id'=>'required|integer|min:1',
                    'revision'=>'required|integer|min:0','last_job'=>'required|integer|min:0','position'=>'required|integer|between:1,65535','minutes'=>'required|integer|between:1,1440']);
                $driver = Driver::whereKey($data['driver_id'])->where('branch_id',$shipment->branch_id)
                    ->where('is_archived',0)->firstOrFail();
                abort_unless($driver->id == $shipment->captain_id,409);
                try {
                    app(Dispatch::class)->offer($shipment->id,$data['agent'],$driver->user_id,
                        $data['position'],$data['minutes'],$request->user(),$data['revision'],$data['last_job']);
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                    if ($request->expectsJson() || $e->getStatusCode() !== 409) throw $e;
                    $message = match ($e->getMessage()) {
                        'BRANCH_COUNT_PENDING' => 'Finish branch reconciliation before sending a new offer.',
                        'TERMS_REVIEW' => 'An operator needs an approved float plan for this membership.',
                        'FLOAT_REQUIRED' => 'An operator needs more float to accept this job.',
                        'DAILY_CONFIRMATION' => 'An operator must confirm daily access before dispatch.',
                        'LOCAL_QUOTE_REQUIRED' => 'Check the local booking price before sending this offer.',
                        default => $e->getMessage() ?: 'Check the current shipment, customer and operator assignments.',
                    };
                    return redirect()->route('shipments.dispatch.index',['mobile'=>$shipment->id])->withErrors(['offer'=>$message]);
                }
                $message = 'Mobile offer sent.';
            }
            return redirect()->route('shipments.dispatch.index',['mobile'=>$shipment->id])->with('dispatch_message',$message);
        }
        $data = $request->validate(['driver_id' => ['nullable', 'integer', 'min:1']]);
        $service->send($request->user(), $shipment->id, isset($data['driver_id']) ? (int) $data['driver_id'] : null);
        return response()->json(['message' => 'Shipment saved to dispatch.', 'url' => fr_route('shipments.dispatch.index')]);
    }
}
