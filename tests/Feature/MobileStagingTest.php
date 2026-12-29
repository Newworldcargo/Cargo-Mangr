<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class MobileStagingTest extends TestCase
{
    use RefreshDatabase;

    public function test_mobile_sessions_require_approval_and_are_role_scoped_and_revocable()
    {
        $path = '/api/v1/mobile/agent/auth';
        $login = ['email' => 'mobile@example.test', 'password' => 'test-only-password'];
        $user = User::create([
            'name' => 'Synthetic agent', 'email' => $login['email'],
            'password' => Hash::make($login['password']), 'role' => 4,
            'verified' => true, 'responsible_mobile' => '+260970000000',
        ]);
        config(['mobile_staging.agent' => [], 'mobile_staging.driver' => [(string) $user->id]]);
        $this->postJson($path.'/login', $login)->assertStatus(401);
        $this->postJson('/api/v1/mobile/driver/auth/login', $login)->assertStatus(401);
        config(['mobile_staging.agent' => [(string) $user->id]]);
        $token = $this->postJson($path.'/login', $login)->assertOk()->json('data.access_token');
        $this->withToken($token)->getJson($path.'/me')->assertOk()->assertJsonPath('data.role', 'agent');
        $this->getJson('/api/v1/mobile/driver/auth/me')->assertStatus(401);
        $this->postJson($path.'/logout')->assertNoContent();
        $this->getJson($path.'/me')->assertStatus(401);
    }

    public function test_guest_contract()
    {
        foreach (['agent', 'driver'] as $role) {
            $path = '/api/v1/mobile/'.$role.'/auth';
            $this->postJson($path.'/login')->assertStatus(422)->assertJsonValidationErrors(['email', 'password']);
            $this->getJson($path.'/me')->assertStatus(401);
        }
        $this->postJson('/api/v1/mobile/admin/auth/login')->assertNotFound();
    }
}
