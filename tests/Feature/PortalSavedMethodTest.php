<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Cargo\Entities\Client;
use Modules\CustomerPortalApi\Models\PortalPaymentMethod;
use Tests\TestCase;

class PortalSavedMethodTest extends TestCase
{
    use RefreshDatabase;

    public function test_web_methods_keep_legacy_shape_and_hide_mobile_prefill(): void
    {
        $user = User::create(['name' => 'Customer', 'email' => 'portal@example.test',
            'password' => bcrypt('fixture'), 'role' => 4, 'verified' => true]);
        $client = Client::create(['user_id' => $user->id, 'code' => 1,
            'name' => $user->name, 'email' => $user->email, 'responsible_mobile' => '000']);
        $this->actingAs($user, 'web')->withSession(['_token' => 'fixture'])->withHeader('X-CSRF-Token', 'fixture');
        $url = '/api/v1/payment-methods';
        $card = $this->postJson($url, ['method' => 'card'])->assertCreated()->json('data.id');
        $legacy = $this->postJson($url, ['method' => 'mobile', 'detail' => 'Legacy'])
            ->assertCreated()->assertJsonPath('data.detail', 'Legacy')->json('data.id');
        $this->patchJson("$url/$legacy/default")->assertOk()->assertJsonPath('data.0.id', $legacy);
        $this->deleteJson("$url/$card")->assertNoContent();
        PortalPaymentMethod::create(['client_id' => $client->id, 'method' => 'mobile',
            'label' => 'Mobile money', 'detail' => 'Masked',
            'mobile_details' => ['phone' => '+260977123456', 'provider' => 'MTN']]);
        $method = $this->getJson($url)->assertOk()->assertJsonCount(2, 'data')->json('data.1');
        $this->assertArrayNotHasKey('phone', $method);
        $this->assertArrayNotHasKey('provider', $method);
    }
}
