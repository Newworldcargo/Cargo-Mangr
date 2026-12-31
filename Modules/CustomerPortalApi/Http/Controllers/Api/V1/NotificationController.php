<?php

namespace Modules\CustomerPortalApi\Http\Controllers\Api\V1;

use App\Notifications\GlobalNotification;
use Modules\Cargo\Entities\Shipment;
use Illuminate\Http\Request;
use Modules\CustomerPortalApi\Http\Resources\NotificationResource;

class NotificationController extends PortalController
{
    public function index(Request $request)
    {
        $notifications = $this->customerInbox()->orderByDesc('notifications.id')->limit(100)->get();

        return $this->success($request, $notifications->map(function ($notification) use ($request) {
            return (new NotificationResource($notification))->resolve($request);
        })->values()->all());
    }

    public function read(Request $request, $notification)
    {
        $model = $this->ownedNotification($notification);
        if (!$model) {
            return $this->problem($request, 'NOT_FOUND', 'Notification not found.', 404);
        }

        if ($model->read_at === null) {
            $model->read_at = now();
            $model->save();
        }

        return $this->success($request, (new NotificationResource($model->fresh()))->resolve($request));
    }

    public function readAll(Request $request)
    {
        $this->customerInbox()->whereNull('read_at')->update(['read_at' => now()]);

        return response()->noContent(204)->withHeaders([
            'X-Request-ID' => (string) $request->attributes->get('portal_request_id'),
        ]);
    }

    // A login may also receive staff, mission and driver alerts. Apply the same
    // ownership test in SQL to listing, individual reads and the bulk update.
    private function customerInbox()
    {
        $client = $this->customerContext->requireClient();
        $owned = Shipment::where('client_id', $client->id);
        return $this->customerContext->user()->notifications()->where(function ($query) use ($owned) {
            $query->where(function ($mobile) use ($owned) {
                $mobile->whereIn('type', ['MobileDelivery', 'MobileDeliveryException', 'MobileProgress'])
                    ->addWhereExistsQuery((clone $owned)->selectRaw('1')
                        ->whereColumn('shipments.id', 'notifications.data->shipment_id')->toBase());
            })->orWhere(function ($legacy) use ($owned) {
                $legacy->where('type', GlobalNotification::class)
                    ->whereIn('data->type', ['new_shipment', 'assigned_shipment', 'aprroved_shipment',
                        'update_shipment', 'shipment_action'])
                    ->addWhereExistsQuery((clone $owned)->selectRaw('1')
                        ->whereColumn('shipments.id', 'notifications.data->message->id')
                        ->whereColumn('shipments.code', 'notifications.data->message->code')->toBase());
            });
        });
    }

    private function ownedNotification($id)
    {
        return $this->customerInbox()->whereKey($id)
            ->first();
    }
}
