<?php

namespace Modules\CustomerPortalApi\Http\Controllers\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Modules\CustomerPortalApi\Services\Portal\PortalBffService;
use Modules\Cargo\Entities\Client;
use Modules\CustomerPortalApi\Http\Resources\PaymentMethodResource;
use Modules\CustomerPortalApi\Models\PortalPaymentMethod;

class PaymentMethodController extends PortalController
{
    public function index(Request $request)
    {
        $methods = PortalPaymentMethod::where('client_id', $this->customerContext->requireClient()->id)
            ->whereNull('archived_at')
            ->orderByDesc('is_default')
            ->orderByDesc('updated_at')
            ->get();

        return $this->success($request, $methods->map(function ($method) use ($request) {
            return (new PaymentMethodResource($method))->resolve($request);
        })->values()->all())->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request)
    {
        $mobile = app(PortalBffService::class)->isMobileRequest($request);
        $structured = $request->input('method') === 'mobile' && $mobile;
        $validator = Validator::make($request->all(), [
            'method' => ['required', 'string', $mobile ? 'in:mobile' : 'in:mobile,card'],
            'label' => ['sometimes', 'nullable', 'string', 'max:255'],
            'detail' => ['sometimes', 'nullable', 'string', 'max:255'],
            'isDefault' => ['sometimes', 'boolean'],
        ] + ($structured ? [
            'phone' => ['required', 'string', 'regex:/^\+[1-9][0-9]{11}$/D'],
            'provider' => ['required', 'string', 'in:MTN,Airtel,Zamtel'],
        ] : []));

        if ($validator->fails()) {
            return $this->problem($request, 'VALIDATION_FAILED', 'Please correct the highlighted fields.', 422, $validator->errors()->toArray());
        }

        $client = $this->customerContext->requireClient();
        $method = DB::transaction(function () use ($client, $request, $structured) {
            Client::whereKey($client->id)->lockForUpdate()->firstOrFail();
            $makeDefault = $request->boolean('isDefault') || !PortalPaymentMethod::where('client_id', $client->id)->whereNull('archived_at')->exists();
            if ($makeDefault) {
                PortalPaymentMethod::where('client_id', $client->id)->update(['is_default' => false]);
            }

            return PortalPaymentMethod::create([
                'client_id' => $client->id,
                'method' => $request->input('method'),
                'label' => $structured ? 'Mobile money' : ($request->input('label') ?: $this->defaultLabel($request->input('method'))),
                'detail' => $structured ? $request->input('provider').' · •••• '.substr($request->input('phone'), -4)
                    : ($request->input('detail') ?: 'Saved for faster checkout'),
                'mobile_details' => $structured ? $request->only(['phone', 'provider']) : null,
                'is_default' => $makeDefault,
                'revision' => 1,
            ]);
        });

        return $this->success($request, (new PaymentMethodResource($method))->resolve($request), 201)->header('Cache-Control', 'private, no-store');
    }

    public function destroy(Request $request, $method)
    {
        return $this->updateMethod($request, $method, true);
    }

    public function makeDefault(Request $request, $method)
    {
        return $this->updateMethod($request, $method, false);
    }

    private function updateMethod(Request $request, $id, bool $archive)
    {
        $client = $this->customerContext->requireClient();
        $mobile = app(PortalBffService::class)->isMobileRequest($request);
        $updated = DB::transaction(function () use ($client, $id, $archive, $mobile) {
            Client::whereKey($client->id)->lockForUpdate()->firstOrFail();
            $active = PortalPaymentMethod::where('client_id', $client->id)->whereNull('archived_at');
            $model = (clone $active)->whereKey($id)
                ->when($mobile, fn ($query) => $query->where('method', 'mobile'))
                ->lockForUpdate()->first();
            if (!$model) {
                return false;
            }

            if ($archive) {
                $model->mobile_details = null;
                $model->archived_at = now();
            } else {
                $active->where('id', '!=', $id)->where('is_default', true)->update(['is_default' => false]);
            }
            $model->is_default = !$archive;
            $model->revision = ((int) ($model->revision ?: 1)) + 1;
            return $model->save();
        });

        if (!$updated) {
            return $this->problem($request, 'NOT_FOUND', 'Payment method not found.', 404);
        }

        return $archive ? response()->noContent(204)->withHeaders([
            'X-Request-ID' => (string) $request->attributes->get('portal_request_id'),
        ]) : $this->index($request);
    }

    private function defaultLabel($method)
    {
        return $method === 'card' ? 'Bank card' : 'Mobile money';
    }
}
