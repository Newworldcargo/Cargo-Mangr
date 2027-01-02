<?php

namespace App\Http\Controllers\Api;

use App\Models\Transxn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Cargo\Entities\{OnlineBookingRequest, Shipment};
use Modules\Cargo\Services\Mobile\{Conversation, Dispatch, LocationExchange, MatchingConsent, Operator, OperatorWallet, Realtime, RiderFare, ServiceStop, Workboard};
use Modules\CustomerPortalApi\Models\StagingCustomerCredential;
use Modules\CustomerPortalApi\Services\Portal\{PortalBffService, PortalCustomerAccess, StagingDeviceGrant, StagingOtp};

final class MobileOperationsController
{
    public function __construct(private Workboard $board, private Dispatch $dispatch)
    {
    }

    private function response(array $data): JsonResponse
    {
        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }

    public function ticket(Request $request, string $role, Realtime $realtime): JsonResponse
    {
        return $this->response($realtime->ticket($request, $role));
    }

    public function dashboard(Request $request, string $role): JsonResponse
    {
        return $this->response($this->board->dashboard(Operator::session($request, $role)));
    }

    public function availability(Request $request, string $role): JsonResponse
    {
        return DB::transaction(function () use ($request, $role) {
            $operator = Operator::session($request, $role);
            $input = $request->validate(['float'=>'sometimes|array','float.termsId'=>'sometimes|integer|min:1',
                'float.feeMinor'=>'sometimes|integer|min:0','float.confirmUntil'=>'sometimes|string|max:40',
                'available' => 'required|boolean', 'revision' => 'required|integer|min:0']);
            return $this->response($operator->setAvailability((bool) $input['available'], $input['revision'], $input['float'] ?? []));
        }, 3);
    }

    public function matchingCapability(Request $request, string $role): JsonResponse
    {
        abort_if($request->query(),415);
        return $this->response(MatchingConsent::capability(Operator::session($request,$role)));
    }

    public function matchingConsent(Request $request, string $role, string $operation): JsonResponse
    {
        abort_unless($request->isJson() && !$request->query(),415);
        return DB::transaction(function () use ($request,$role,$operation) {
            $op = Operator::session($request,$role);
            if ($operation === 'end') {
                $input = $request->validate(['consentId'=>['required','string','regex:/^[a-f0-9]{32}$/D']]);
                abort_if(array_diff_key($request->json()->all(),$input),422);
                return $this->response(MatchingConsent::end($op,$input['consentId']));
            }
            abort_if(\Illuminate\Support\Facades\RateLimiter::hit('matching-start:'.$op->grant->id,60) > 12,429);
            $input = $request->validate(['revision'=>'required|integer|min:1','consent'=>'required|accepted','foreground'=>'required|accepted','showArea'=>'sometimes|boolean']);
            abort_if(array_diff_key($request->json()->all(),$input)
                || $input['consent'] !== true || $input['foreground'] !== true,422);
            $receipt = MatchingConsent::start($op,(int)$input['revision'], ($input['showArea'] ?? false) === true);
            if ($op->grant->app === 'agent') $receipt['matchingAccuracyMeters'] = self::AGENT_MATCHING_METRES;
            return $this->response($receipt);
        },3);
    }

    // Only pre-assignment agent discovery can use an indoor network fix.
    private const AGENT_MATCHING_METRES = 500;

    public function matchingCheckIn(Request $request, string $role): JsonResponse
    {
        $op = Operator::session($request,$role);
        abort_if(\Illuminate\Support\Facades\RateLimiter::hit('matching-check-in:'.$op->grant->id,60) > 12,429);
        abort_unless($request->isJson() && !$request->query(),415);
        abort_unless(MatchingConsent::enabled($op),403,'Matching check-in unavailable.');
        $input = $request->validate([
            'latitude'=>'required|numeric|between:-90,90','longitude'=>'required|numeric|between:-180,180',
            'accuracyMeters'=>'required|numeric|between:0.1,'.($role === 'agent' ? self::AGENT_MATCHING_METRES : 100),'capturedAt'=>'required|integer',
            'consent'=>'required|accepted','foreground'=>'required|accepted','revision'=>'required|integer|min:1',
            'consentId'=>['required','string','regex:/^[a-f0-9]{32}$/D'],
        ]);
        abort_if(array_diff_key($request->json()->all(),$input) || $input['consent'] !== true || $input['foreground'] !== true,422);
        abort_unless($input['capturedAt'] <= time() && $input['capturedAt'] > time()-60,422);
        $equipment = MatchingConsent::equipment($op);
        abort_unless($equipment && $op->deviceHash,403);
        try {
            app(\Modules\Cargo\Services\Mobile\DeliveryMatching::class)->observe([
                'grant'=>$op->grant->id,'role'=>$role,'consent'=>true,'position'=>[
                    'lat'=>$input['latitude'],'lon'=>$input['longitude']],
                'observed_at'=>$input['capturedAt'],'vehicle'=>$equipment['vehicle'],
                'capacity_g'=>$equipment['capacity_g'],'availability_revision'=>$input['revision'],
            ],$op->deviceHash,$input['consentId']);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $error) {
            throw $error;
        } catch (\RuntimeException $error) {
            abort(503,'Matching check-in unavailable.');
        }
        return $this->response(['accepted'=>true,'consentId'=>$input['consentId'],'revision'=>(int)$input['revision'],
            'expiresAt'=>(int)$input['capturedAt']+60,'serverTime'=>time()]);
    }

    public function conversations(Request $request, string $role, Conversation $chat, ?int $assignment = null): JsonResponse
    {
        return DB::transaction(function () use ($request, $role, $chat, $assignment) {
            if ($role === 'customer') {
                [$user, $access] = $this->customer($request);
            } else {
                $operator = Operator::session($request, $role);
                $user = $operator->user;
                $access = $operator->grant;
            }
            if ($request->isMethod('post')) {
                abort_unless($assignment && $request->isJson() && !$request->query(), 415);
                if ($request->is('*/conversations/*/read')) {
                    $input = $request->validate([
                        'receipts' => 'required|array|min:1|max:50',
                        'receipts.*' => 'required|string|uuid|distinct:ignore_case',
                    ]);
                    abort_unless(array_is_list($input['receipts']), 422);
                    $input['action'] = 'read';
                } else {
                    $input = $request->validate(Conversation::rules());
                }
            } else {
                $input = $request->validate($assignment
                    ? ['after' => 'sometimes|integer|min:0'] : ['before' => 'sometimes|integer|min:1']);
            }
            return $this->response($chat->participant($role, $user->id, $access, $assignment, $input));
        }, 3);
    }

    public function activity(Request $request, string $role): JsonResponse
    {
        $operator = Operator::session($request, $role);
        $input = $request->validate(['after' => 'sometimes|integer|min:0']);
        return $this->response($this->board->activity($operator, $input['after'] ?? 0));
    }

    public function acknowledge(Request $request, string $role): JsonResponse
    {
        return DB::transaction(function () use ($request, $role) {
            $operator = Operator::session($request, $role);
            abort_unless($request->isJson() && !$request->query(), 415);
            $input = $request->validate([
                'receipts' => 'required|array|min:1|max:50',
                'receipts.*' => 'required|string|uuid|distinct:ignore_case',
            ]);
            abort_unless(array_is_list($input['receipts']), 422);
            return $this->response($this->board->acknowledge($operator, $input['receipts']));
        }, 3);
    }

    public function assignments(Request $request, string $role): JsonResponse
    {
        $operator = Operator::session($request, $role);
        $input = $request->validate(['page' => 'sometimes|integer|min:1|max:10000']);
        $items = $this->board->active($operator)->with('packages')->orderBy('a.position')->orderBy('a.id')
            ->offset((($input['page'] ?? 1) - 1) * 50)->limit(51)->get();
        $payments = RiderFare::payments($items->pluck('assignment')->all());
        $quotes = (new OperatorWallet($operator))->quotes($items->take(50)->where('state',$role.'_offer')->pluck('id')->all());
        return $this->response(['items' => $items->take(50)->map(fn ($s) => $this->board->item($operator, $s, $quotes, $payments)),
            'hasMore' => $items->count() > 50]);
    }

    public function scan(Request $request, string $role, int $assignment): JsonResponse
    {
        $operator = Operator::session($request, $role);
        $input = $request->validate(['reference' => 'required|string|max:80']);
        $s = $this->board->active($operator)->where('a.id', $assignment)->firstOrFail();
        abort_if($s->state === $role.'_offer', 409);
        Dispatch::scan($s, $input['reference']);
        return $this->response($this->board->item($operator, $s, [], RiderFare::payments([$assignment])));
    }

    public function incident(Request $request, string $role, int $assignment): JsonResponse
    {
        return DB::transaction(function () use ($request, $role, $assignment) {
            $operator = Operator::session($request, $role);
            abort_unless($request->isJson() && !$request->query(), 415);
            $input = $request->validate([
                'revision' => 'required|integer|min:1|max:2147483647',
                'action' => 'required|in:report,tender',
                'issue' => 'required_if:action,report|prohibited_if:action,tender|string|max:24',
                'reference' => 'required_if:action,tender|prohibited_if:action,report|string|max:80',
            ]);
            return $this->response(Workboard::receipt($this->dispatch->incident($operator, $assignment, $input)));
        }, 3);
    }

    public function act(Request $request, string $role, int $assignment): JsonResponse
    {
        return DB::transaction(function () use ($request, $role, $assignment) {
            $operator = Operator::session($request, $role);
            $input = $request->validate(['revision' => 'required|integer|min:1|max:2147483647',
                'action' => 'required|in:accept,decline,collect,release,receive,present',
                'collection'=>'sometimes|array:amountMinor,method',
                'collection.amountMinor'=>'required_with:collection|integer|min:1',
                'collection.method'=>'required_with:collection|in:cash_payment,airtel,mtn,zamtel',
                'float'=>'sometimes|array','float.termsId'=>'sometimes|integer|min:1','float.feeMinor'=>'sometimes|integer|min:0',
                'reference' => 'sometimes|string|max:80', 'counted'=>'sometimes|prohibited_if:action,accept,decline|integer|min:0|max:2147483647']);
            $event = $this->dispatch->act($assignment, $role, $operator->user->id, $operator, $input);
            return $this->response(Workboard::receipt($event));
        }, 3);
    }

    private function customer(Request $request): array
    {
        abort_unless(StagingDeviceGrant::enabled(), 404);
        if ($credential = StagingCustomerCredential::forOperations($request)) {
            return [$credential, $credential->client];
        }
        $portal = app(PortalBffService::class);
        $user = $portal->authenticateMobileToken($request);
        abort_unless($user && $user->verified && StagingOtp::customer($user)
            && StagingDeviceGrant::lookup('customer', (string) $request->bearerToken()), 401);
        if ($request->isMethod('post')) abort_unless($portal->validMobileCsrf($request), 419);
        return [$user, app(PortalCustomerAccess::class)->clientFor($user)];
    }

    public function currentStop(Request $request, string $role, ServiceStop $stops): JsonResponse
    {
        return $this->response($stops->status(Operator::session($request, $role)));
    }

    public function changeStop(Request $request, string $role, string $operation, ServiceStop $stops): JsonResponse
    {
        return DB::transaction(function () use ($request, $role, $operation, $stops) {
            $operator = Operator::session($request, $role);
            abort_unless($request->isJson() && !$request->query(), 415);
            if ($operation === 'end') {
                $input = $request->validate(['sessionId' => 'required|uuid']);
                return $this->response($stops->end($operator, $input['sessionId']));
            }
            $input = $request->validate(['assignmentId' => 'required|integer|min:1', 'revision' => 'required|integer|min:1']);
            return $this->response($stops->start($operator, $input['assignmentId'], $input['revision']));
        }, 3);
    }

    public function customerLocation(Request $request, int $assignment, string $operation, LocationExchange $exchange): JsonResponse
    {
        if (in_array($operation, ['watch', 'snapshot', 'unwatch'], true)) {
            abort_unless(StagingDeviceGrant::enabled(), 404);
            $client = StagingCustomerCredential::forOperations($request)?->client
                ?? app(PortalBffService::class)->liveLocationClient($request);
        } else {
            [, $client] = $this->customer($request);
        }
        abort_unless($client, 403);
        return $this->response($exchange->view($request, $assignment, $operation, $client));
    }

    public function dispatchLocation(Request $request, int $assignment, string $operation, LocationExchange $exchange): JsonResponse
    {
        return $this->response($exchange->view($request, $assignment, $operation, null));
    }

    public function liveLocation(Request $request, string $role, int $assignment, string $operation, LocationExchange $exchange): JsonResponse
    {
        return $this->response($exchange->live($request, $assignment, $operation, Operator::session($request, $role)));
    }

    public function locationReply(Request $request, string $role, int $assignment, LocationExchange $exchange): JsonResponse
    {
        return $this->response($exchange->reply($request, $assignment, Operator::session($request, $role)));
    }

    public function nearbyAreas(Request $request): JsonResponse
    {
        [$user] = $this->customer($request);
        abort_if(\Illuminate\Support\Facades\RateLimiter::hit('nearby-areas:'.$user->id,60) > 12,429);
        $point = $request->validate(['latitude'=>'required|numeric|between:-90,90','longitude'=>'required|numeric|between:-180,180']);
        $areas = app(\Modules\Cargo\Services\Mobile\DeliveryMatching::class)
            ->nearbyAreas($user->id, (float)$point['latitude'], (float)$point['longitude']);
        return $this->response(['areas'=>$areas, 'serverTime'=>time()])->header('Cache-Control','private, no-store');
    }

    private function confirmedDeliveries(int $customer, int $client)
    {
        return DB::table('mobile_assignments as a')
            ->join('shipments as s', 's.id', '=', 'a.shipment_id')
            ->join('mobile_dispatch_events as e', 'e.assignment_id', '=', 'a.id')
            ->where('a.customer_id', $customer)->where('e.user_id', $customer)
            ->where('a.client_id', $client)->where('s.client_id', $client)
            // Direct deliveries belong to the agent. A team delivery belongs to its final driver.
            ->where(fn ($q) => $q->where(fn ($team) => $team->whereNotNull('a.driver_id')->whereNotNull('a.driver_grant'))
                ->orWhere(fn ($direct) => $direct->whereNull('a.driver_id')->whereNull('a.driver_grant')->whereNotNull('a.agent_grant')))
            ->where('s.status_id', Shipment::DELIVERED_STATUS)
            ->where('a.state', 'delivered')->whereNull('a.active_shipment')
            ->whereColumn('e.revision', 'a.revision')->where('e.actor', 'customer')
            ->where('e.action', 'confirm')->where('e.state', 'delivered')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('mobile_assignments as newer')
                ->whereColumn('newer.shipment_id', 'a.shipment_id')->whereColumn('newer.id', '>', 'a.id'));
    }

    public function rateRider(Request $request, int $assignment): JsonResponse
    {
        [$user, $client] = $this->customer($request);
        $stars = $request->json('stars');
        abort_unless(is_int($stars) && $stars >= 1 && $stars <= 5, 422);
        return DB::transaction(function () use ($user, $client, $assignment, $stars) {
            $row = $this->confirmedDeliveries($user->id, $client->id)
                ->where('a.id', $assignment)->lockForUpdate()->first(['a.rider_stars']);
            abort_unless($row, 404);
            // A retry may acknowledge the original score but never replace it.
            abort_if($row->rider_stars !== null && (int)$row->rider_stars !== $stars, 409);
            if ($row->rider_stars === null) {
                DB::table('mobile_assignments')->where('id', $assignment)
                    ->update(['rider_stars'=>$stars, 'rider_rated_at'=>now()]);
            }
            return $this->response(['id'=>$assignment, 'stars'=>$stars]);
        }, 3);
    }

    public function customerDashboard(Request $request): JsonResponse
    {
        [$user, $client] = $this->customer($request);
        $shipments = Shipment::where('client_id', $client->id);
        $pending = DB::table('mobile_assignments as a')->join('shipments as s', 's.id', '=', 'a.active_shipment')
            ->where('a.customer_id', $user->id)->where('s.client_id', $client->id)
            ->whereColumn('a.branch_id', 's.branch_id')->where(fn ($q) => Dispatch::captainMatches($q,'s'))
            ->whereColumn('a.shipment_revision', 's.revision')->where('s.status_id', Shipment::RECIVED_STATUS)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('mobile_delivery_incidents')->whereColumn('open_assignment', 'a.id'))
            ->where('a.state', 'awaiting_customer')->orderBy('a.id')->get(['a.id', 'a.revision', 's.code', 'a.shipment_id as shipmentId']);
        $payments = RiderFare::payments($pending->pluck('id')->all());
        foreach ($pending as $item) {
            if (isset($payments[$item->id])) $item->payment = $payments[$item->id];
        }
        // Only a staff-approved search can expose an unpaid direct trip.
        $searches = DB::table('mobile_match_requests as m')
            ->join('shipments as s', 's.id', '=', 'm.shipment_id')
            ->join('clients as owner', 'owner.id', '=', 's.client_id')
            ->where('s.client_id', $client->id)->where('owner.user_id', $user->id)
            ->where(function ($q) {
                $q->where('s.paid',true);
                if (app()->environment('staging')) {
                    $q->orWhereExists(fn ($fare) => $fare->selectRaw('1')->from('local_rider_fares')
                        ->whereColumn('shipment_id','s.id'));
                }
            })
            ->where('s.status_id', Shipment::APPROVED_STATUS)
            ->whereNull('s.captain_id')->whereNull('s.mission_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('mobile_assignments as a')
                ->whereColumn('a.shipment_id', 's.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('mobile_match_requests as newer')
                ->whereColumn('newer.shipment_id', 'm.shipment_id')->whereColumn('newer.id', '>', 'm.id'))
            ->where(fn ($q) => $q->where('m.state', 'expired')
                ->orWhere(fn ($w) => $w->where('m.state', 'waiting')->whereColumn('m.active_shipment', 's.id')))
            ->get(['m.shipment_id', 'm.state', 'm.created_at', 'm.expires_at', 's.branch_id'])
            ->filter(fn ($row) => \Modules\Cargo\Services\Mobile\DeliveryMatching::enabled((int) $row->branch_id))
            ->map(fn ($row) => [
                'shipmentId' => (string) $row->shipment_id,
                'startedAt' => \Carbon\Carbon::parse($row->expires_at)->subMinutes(15)->getTimestamp(),
                'stage' => $row->state === 'waiting' && $row->expires_at > now()->toDateTimeString() ? 'matching' : 'timed_out',
                'expiresAt' => \Carbon\Carbon::parse($row->expires_at)->getTimestamp(),
            ]);
        return $this->response([
            'ratingDue' => $this->confirmedDeliveries($user->id, $client->id)
                ->whereNull('a.rider_stars')->orderByDesc('e.id')->first(['a.id','s.code']),
            'pendingBookings' => OnlineBookingRequest::where('client_id', $client->id)->where('status', 'pending')->count(),
            'shipments' => (clone $shipments)->count(),
            'delivered' => (clone $shipments)->where('status_id', Shipment::DELIVERED_STATUS)->count(),
            'unpaidInvoices' => Transxn::whereHas('shipment', fn ($q) => $q->where('client_id', $client->id))
                ->whereNotIn('status', [...Transxn::settledStatuses(), Transxn::STATUS_VOIDED_DUPLICATE, Transxn::STATUS_REFUNDED])->count(),
            // A dispatch phase grants no access to operator identities or location.
            'deliveryStages' => DB::table('mobile_assignments as a')
                ->join('shipments as s', 's.id', '=', 'a.active_shipment')
                ->where('a.customer_id', $user->id)->where('a.client_id', $client->id)->where('s.client_id', $client->id)
                ->whereColumn('a.shipment_id', 's.id')->whereColumn('a.branch_id', 's.branch_id')
                ->where(fn ($q) => Dispatch::captainMatches($q,'s'))->whereColumn('a.shipment_revision', 's.revision')
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('mobile_delivery_incidents')->whereColumn('open_assignment', 'a.id'))
                ->where(function ($q) {
                    $q->whereIn('a.state', ['assigned', 'collected', 'handover', 'in_transit', 'awaiting_customer'])
                        ->orWhere(fn ($offer) => $offer->whereIn('a.state', ['agent_offer', 'driver_offer'])->whereNotNull('a.expires_at'));
                })
                ->get(['a.shipment_id as shipmentId', 'a.state', 'a.created_at', 'a.expires_at'])
                ->map(fn ($row) => [
                    'shipmentId' => (string) $row->shipmentId,
                    ...($row->expires_at && $row->created_at ? ['startedAt' => \Carbon\Carbon::parse($row->created_at)->getTimestamp()] : []),
                    'stage' => in_array($row->state, ['agent_offer', 'driver_offer'], true) ? ($row->expires_at > now()->toDateTimeString() ? 'searching' : 'timed_out') : $row->state,
                    'expiresAt' => $row->expires_at ? \Carbon\Carbon::parse($row->expires_at)->getTimestamp() : null,
                ])->concat($searches)->values(),
            'locationAssignments' => DB::table('mobile_assignments as a')
                ->join('mobile_service_stops as stop', 'stop.assignment_id', '=', 'a.id')
                ->join('staging_mobile_grants as device', 'device.device_hash', '=', 'stop.device_hash')
                ->whereColumn('stop.grant_id', 'device.access_version')
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('mobile_access_events as newer')
                    ->whereColumn('newer.user_id', 'stop.user_id')->whereColumn('newer.app', 'stop.role')
                    ->whereColumn('newer.id', '>', 'stop.grant_id'))
                ->whereColumn('stop.revision', 'a.revision')->whereColumn('stop.position', 'a.position')
                ->where('stop.expires_at', '>', now())
                ->join('shipments as s', 's.id', '=', 'a.active_shipment')
                ->where('a.customer_id', $user->id)->where('a.client_id', $client->id)->where('s.client_id', $client->id)
                ->whereColumn('a.shipment_revision', 's.revision')->whereIn('a.state', ['assigned', 'in_transit'])
                ->get(['a.id', 'a.state', 'a.shipment_id as shipmentId']),
            'awaitingConfirmation' => $pending,
        ]);
    }

    public function confirmation(Request $request, int $assignment): JsonResponse
    {
        [$user, $client] = $this->customer($request);
        $input = validator($request->query(), [
            'revision' => 'required|integer|min:1|max:2147483647',
        ])->validate();

        // The journal holds the revision before confirmation. Only the next
        // event on the latest assignment can prove this particular transition.
        $event = DB::table('mobile_assignments as a')
            ->join('shipments as s', 's.id', '=', 'a.shipment_id')
            ->join('mobile_dispatch_events as e', 'e.assignment_id', '=', 'a.id')
            ->where('a.id', $assignment)->where('a.customer_id', $user->id)
            ->where('a.client_id', $client->id)->where('s.client_id', $client->id)
            ->where('s.status_id', Shipment::DELIVERED_STATUS)
            ->where('a.state', 'delivered')->whereNull('a.active_shipment')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('mobile_assignments as newer')
                ->whereColumn('newer.shipment_id', 'a.shipment_id')->whereColumn('newer.id', '>', 'a.id'))
            ->whereColumn('e.revision', 'a.revision')->where('e.revision', (int) $input['revision'] + 1)
            ->where('e.user_id', $user->id)->where('e.actor', 'customer')
            ->where('e.action', 'confirm')->where('e.state', 'delivered')
            ->first(['e.*', 'a.shipment_id as shipmentId']);
        abort_unless($event && $event->receipt && $event->created_at, 404);

        return $this->response(Workboard::receipt($event) + ['shipmentId' => (int) $event->shipmentId]);
    }

    public function confirm(Request $request, int $assignment): JsonResponse
    {
        return DB::transaction(function () use ($request, $assignment) {
            [$user, $client] = $this->customer($request);
            $input = $request->validate(['revision' => 'required|integer|min:1|max:2147483647', 'received' => 'accepted',
                'collection'=>'sometimes|array:amountMinor,method',
                'collection.amountMinor'=>'required_with:collection|integer|min:1',
                'collection.method'=>'required_with:collection|in:cash_payment,airtel,mtn,zamtel',]);
            abort_unless(DB::table('mobile_assignments')->where('id', $assignment)->where('client_id', $client->id)->exists(), 404);
            $event = $this->dispatch->act($assignment, 'customer', $user->id, null, ['action' => 'confirm'] + $input);
            return $this->response(Workboard::receipt($event));
        }, 3);
    }
}
