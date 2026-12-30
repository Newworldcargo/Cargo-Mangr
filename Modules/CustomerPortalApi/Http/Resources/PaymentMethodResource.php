<?php

namespace Modules\CustomerPortalApi\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class PaymentMethodResource extends JsonResource
{
    public function toArray($request)
    {
        $details = $this->method === 'mobile' && !$this->archived_at
            && app(\Modules\CustomerPortalApi\Services\Portal\PortalBffService::class)->isMobileRequest($request)
            ? $this->mobile_details : null;
        return [
            'id' => (string) $this->id,
            'method' => $this->method,
            'label' => $this->label ?: ucfirst(str_replace('-', ' ', $this->method)),
            'detail' => $this->detail ?: 'Saved for faster checkout',
            'isDefault' => (bool) $this->is_default,
            'revision' => (int) ($this->revision ?: 1),
            'createdAt' => $this->created_at ? $this->created_at->toIso8601String() : null,
            'updatedAt' => $this->updated_at ? $this->updated_at->toIso8601String() : null,
        ] + array_intersect_key($details ?? [], ['provider'=>true, 'phone'=>true]);
    }
}
