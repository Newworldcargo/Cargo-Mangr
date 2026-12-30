<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use Modules\Cargo\Services\Mobile\Operator;
use Modules\Cargo\Services\Mobile\Workboard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Cargo\Entities\Shipment;
use Modules\CustomerPortalApi\Services\Portal\StagingDeviceGrant;
use Modules\Users\Services\MobileAccess;

final class MobileDriverDeliveryController
{
    public function show(Request $request, string $shipment, MobileAccess $access): JsonResponse
    {
        $pilot = config('mobile_staging.driver_delivery_user_id');
        // A scheduled mobile assignment is independently authorized after Driver acceptance.
        // Preserve the published app's strict status-5 lookup and the original single-user pilot.
        if ($pilot === null && StagingDeviceGrant::enabled()) {
            $operator = Operator::session($request, 'driver');
            $item = app(Workboard::class)->active($operator)->where('shipments.id', $shipment)
                ->where('shipments.status_id', Shipment::CAPTAIN_ASSIGNED_STATUS)
                ->where('a.state', '!=', 'driver_offer')->firstOrFail();
            return response()->json(['data' => [
                'id' => (int) $item->id, 'code' => $item->code, 'status_id' => (int) $item->status_id,
            ]])->header('Cache-Control', 'private, no-store');
        }
        abort_unless(StagingDeviceGrant::enabled() && (is_string($pilot) || is_int($pilot))
            && preg_match('/^[1-9][0-9]*$/D', (string) $pilot), 404);

        // Only a current, explicitly granted Driver device can read operational data.
        $grant = StagingDeviceGrant::lookup('driver', (string) $request->bearerToken());
        abort_unless($grant, 401);
        abort_unless((string) $grant->user_id === (string) $pilot, 404);
        $user = User::find($grant->user_id);
        $version = (int) $grant->access_version;
        abort_unless($version > 0 && StagingDeviceGrant::matches($grant, $user)
            && $access->version($user, 'driver') === $version, 401);

        $event = $access->latest($user->id, 'driver');
        abort_unless($event && (int) $event->id === $version && $event->profile_id && $event->branch_id, 401);
        $delivery = Shipment::query()->whereKey($shipment)
            ->where('captain_id', $event->profile_id)
            ->where('branch_id', $event->branch_id)
            ->where('status_id', Shipment::CAPTAIN_ASSIGNED_STATUS)
            ->first(['id', 'code', 'status_id']);
        abort_unless($delivery, 404);

        return response()->json(['data' => [
            'id' => (int) $delivery->id,
            'code' => $delivery->code,
            'status_id' => (int) $delivery->status_id,
        ]])->header('Cache-Control', 'private, no-store');
    }
}
