<?php

namespace Modules\CustomerPortalApi\Http\Controllers\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Cargo\Entities\Shipment;
use Modules\Cargo\Entities\OnlineBookingRequest;
use Modules\CustomerPortalApi\Http\Resources\OnlineBookingResource;
use Modules\CustomerPortalApi\Http\Resources\PublicTrackingResource;
use Modules\CustomerPortalApi\Http\Resources\ShipmentResource;

class ShipmentController extends PortalController
{
    public function bookings(Request $request)
    {
        $client = $this->customerContext->client();
        if (!$client) return $this->problem($request, 'FORBIDDEN', 'This account is not enabled for the customer portal.', 403);

        $perPage = min(max((int) $request->query('per_page', 20), 1), config('customerportalapi.max_per_page', 50));
        $paginator = OnlineBookingRequest::where('client_id', $client->id)->with('shipment:id,code')
            ->orderByDesc('submitted_at')->orderByDesc('id')->cursorPaginate($perPage);

        return $this->success($request, collect($paginator->items())
            ->map(fn ($booking) => (new OnlineBookingResource($booking))->resolve($request))->values()->all(), 200, [
                'nextCursor' => optional($paginator->nextCursor())->encode(),
            ]);
    }

    public function booking(Request $request, $booking)
    {
        $client = $this->customerContext->client();
        if (!$client) return $this->problem($request, 'FORBIDDEN', 'This account is not enabled for the customer portal.', 403);
        $model = OnlineBookingRequest::where('client_id', $client->id)->with('shipment:id,code')->find($booking);
        if (!$model) return $this->problem($request, 'NOT_FOUND', 'Booking not found.', 404);

        return $this->success($request, (new OnlineBookingResource($model))->resolve($request) + $this->routePoints($model) + $this->deliveryDetails($model));
    }

    public function cancelBooking(Request $request, $booking)
    {
        $client = $this->customerContext->requireClient();
        return DB::transaction(function () use ($client, $booking, $request) {
            // Conversion takes the same row lock. Never cancel a linked shipment here.
            $model = OnlineBookingRequest::where('client_id', $client->id)->where('service', 'local')
                ->lockForUpdate()->find($booking);
            if (!$model) return $this->problem($request, 'NOT_FOUND', 'Booking not found.', 404);
            if ($model->status !== 'pending' || $model->shipment_id || trim((string)$request->header('If-Match'), '"') !== '1') {
                return $this->problem($request, 'REVISION_CONFLICT', 'Booking changed. Refresh before continuing.', 409);
            }
            $model->update(['status'=>'cancelled', 'processed_at'=>now()]);
            return $this->success($request, (new OnlineBookingResource($model))->resolve($request));
        }, 3);
    }

    public function cancellationFeedback(Request $request, $booking)
    {
        $client = $this->customerContext->requireClient();
        $data = $request->validate([
            'reasons'=>['required_without:comment','array','max:8'],
            'reasons.*'=>['string','distinct','in:plans_changed,wrong_address,another_option,delay,price,vehicle,contact,other,courier_requested,courier_conduct,no_progress'],
            'comment'=>['nullable','string','max:500'],
        ]);
        return DB::transaction(function () use ($client, $booking, $request, $data) {
            $model = OnlineBookingRequest::where('client_id', $client->id)->where('service','local')
                ->lockForUpdate()->find($booking);
            if (!$model) return $this->problem($request, 'NOT_FOUND', 'Booking not found.', 404);
            $payload = $model->payload;
            if ($model->status !== 'cancelled' || $model->shipment_id) {
                return $this->problem($request, 'INVALID_STATE_TRANSITION', 'This booking is not cancelled.', 409);
            }
            $feedback = ['reasons'=>array_values($data['reasons'] ?? []), 'comment'=>trim($data['comment'] ?? '')];
            if (isset($payload['cancellationFeedback']) && $payload['cancellationFeedback'] != $feedback) {
                return $this->problem($request, 'REVISION_CONFLICT', 'Feedback was already received.', 409);
            }
            $payload['cancellationFeedback'] = $feedback;
            $model->update(['payload'=>$payload]);
            return $this->success($request, ['received'=>true]);
        }, 3);
    }

    public function index(Request $request)
    {
        $client = $this->customerContext->client();
        if (!$client) {
            return $this->problem($request, 'FORBIDDEN', 'This account is not enabled for the customer portal.', 403);
        }

        $perPage = min(max((int) $request->query('per_page', 20), 1), config('customerportalapi.max_per_page', 50));
        $query = Shipment::query()
            ->where('client_id', $client->id)
            ->with(['consignment.trackingHistory', 'from_address', 'packages'])
            ->orderByDesc('updated_at')
            ->orderByDesc('id');

        $search = trim((string) $request->query('q', ''));
            if ($search !== '') {
                $needle = substr($search, 0, 100);
                $query->where(function ($searchQuery) use ($needle) {
                    $searchQuery->where('code', 'like', '%' . $needle . '%')
                        ->orWhere('reciver_address', 'like', '%' . $needle . '%')
                        ->orWhere('to_address', 'like', '%' . $needle . '%')
                        ->orWhere('next_destination', 'like', '%' . $needle . '%')
                        ->orWhereHas('consignment', function ($consignmentQuery) use ($needle) {
                            $consignmentQuery->where('source', 'like', '%' . $needle . '%')
                                ->orWhere('destination', 'like', '%' . $needle . '%');
                        });
                });
            }

        $status = strtolower(trim((string) $request->query('status', '')));
        if ($status === 'delivered') {
            $query->where('status_id', Shipment::DELIVERED_STATUS);
        } elseif ($status === 'active') {
            $query->where(function ($statusQuery) {
                $statusQuery->whereNull('status_id')
                    ->orWhere('status_id', '!=', Shipment::DELIVERED_STATUS);
            });
        }

        $paginator = $query->cursorPaginate($perPage);
        $linked = OnlineBookingRequest::where('client_id', $client->id)->whereIn('service', ['local', 'intercity'])
            ->whereIn('shipment_id', collect($paginator->items())->pluck('id'))->get()->keyBy('shipment_id');
        $data = collect($paginator->items())->map(function ($shipment) use ($request, $linked) {
            $booking = $linked->get($shipment->id);
            $data = (new ShipmentResource($shipment))->resolve($request);
            if ($booking) $data['service'] = $booking->service;
            return $data + $this->routePoints($booking);
        })->values()->all();

        return $this->success($request, $data, 200, [
            'nextCursor' => optional($paginator->nextCursor())->encode(),
        ]);
    }

    public function show(Request $request, $shipment)
    {
        $client = $this->customerContext->client();
        if (!$client) {
            return $this->problem($request, 'FORBIDDEN', 'This account is not enabled for the customer portal.', 403);
        }

        $model = Shipment::query()
            ->where('client_id', $client->id)
            ->where('id', $shipment)
            ->with(['consignment.trackingHistory', 'from_address', 'packages'])
            ->first();

        if (!$model) {
            return $this->problem($request, 'NOT_FOUND', 'Shipment not found.', 404);
        }

        $booking = OnlineBookingRequest::where('client_id', $client->id)->whereIn('service', ['local', 'intercity'])
            ->where('shipment_id', $model->id)->first();
        $data = (new ShipmentResource($model))->resolve($request);
        if ($booking) $data['service'] = $booking->service;
        return $this->success($request, $data + $this->routePoints($booking) + $this->deliveryDetails($booking));
    }

    // Only owned detail reads include stop contacts. Never return the raw draft.
    private function deliveryDetails(?OnlineBookingRequest $booking): array
    {
        if (!$booking || $booking->service !== 'local') return [];
        $form = $booking->payload['form'] ?? [];
        return ['deliveryDetails'=>[
            'sender'=>['name'=>$booking->sender_name, 'phone'=>$booking->sender_phone],
            'recipient'=>['name'=>$booking->recipient_name, 'phone'=>$booking->recipient_phone],
            'vehicle'=>$form['vehicleType'] ?? null,
            'schedule'=>$booking->schedule,
            'scheduledAt'=>$booking->schedule === 'scheduled' ? ($form['scheduledAt'] ?? null) : null,
            'quoteMinor'=>(int) round((float)$booking->quoted_amount * 100),
            'currency'=>$booking->currency,
        ]];
    }

    private function routePoints(?OnlineBookingRequest $booking): array
    {
        if (!$booking || !in_array($booking->service, ['local', 'intercity'], true)) return [];
        $form = $booking->payload['form'] ?? [];
        $points = [];
        foreach (['pickup', 'destination'] as $key) {
            $lat = $form[$key.'Latitude'] ?? null;
            $lng = $form[$key.'Longitude'] ?? null;
            if (!is_numeric($lat) || !is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180) return [];
            $points[$key] = ['latitude' => (float) $lat, 'longitude' => (float) $lng];
        }
        return ['routePoints' => $points];
    }

    public function publicTracking(Request $request, $trackingNumber)
    {
        $trackingNumber = trim((string) $trackingNumber);
        if ($trackingNumber === '') {
            return $this->problem($request, 'TRACKING_NOT_FOUND', 'Tracking number not found.', 404);
        }

        $shipment = Shipment::query()
            ->where('code', $trackingNumber)
            ->with(['consignment.trackingHistory', 'from_address', 'packages'])
            ->first();

        if (!$shipment) {
            return $this->problem($request, 'TRACKING_NOT_FOUND', 'Tracking number not found.', 404);
        }

        return $this->success($request, (new PublicTrackingResource($shipment))->resolve($request));
    }
}
