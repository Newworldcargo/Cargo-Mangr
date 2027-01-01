<?php

namespace Modules\CustomerPortalApi\Services\Portal;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Modules\CustomerPortalApi\Models\StagingCustomerCredential;
use App\Models\User;

class CustomerContext
{
    public function __construct(private readonly PortalCustomerAccess $portalAccess)
    {
    }

    public function user()
    {
        $credential = request()->attributes->get(StagingCustomerCredential::class);
        if ($credential instanceof StagingCustomerCredential && $credential->device()) {
            // Customer-facing fields only. Never hydrate the admin or set a web principal.
            return (new User())->forceFill([
                'id' => $credential->id, 'name' => $credential->client->name, 'email' => $credential->email,
                'responsible_mobile' => $credential->client->responsible_mobile, 'verified' => true,
            ]);
        }
        return Auth::guard('web')->user();
    }

    public function client()
    {
        $credential = request()->attributes->get(StagingCustomerCredential::class);
        if ($credential instanceof StagingCustomerCredential) {
            return $credential->device() ? $credential->client : null;
        }
        $user = $this->user();

        return $this->portalAccess->clientFor($user);
    }

    public function requireClient()
    {
        $client = $this->client();

        if (!$client) {
            throw new AuthorizationException('The authenticated account is not a customer portal account.');
        }

        return $client;
    }
}
