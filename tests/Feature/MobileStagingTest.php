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
        $this->assertDatabaseHas('staging_mobile_grants', ['user_id' => $user->id, 'role' => 'agent']);
        \Illuminate\Support\Carbon::setTestNow(now()->addDays(45));
        try {
            $this->withToken($token)->getJson($path.'/me')->assertOk();
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
        $this->withToken($token)->getJson($path.'/me')->assertOk()->assertJsonPath('data.role', 'agent');
        $this->getJson('/api/v1/mobile/driver/auth/me')->assertStatus(401);
        $this->postJson($path.'/logout')->assertNoContent();
        $this->getJson($path.'/me')->assertStatus(401);
    }

    public function test_recovery_requires_approval_and_invalidates_existing_sessions()
    {
        $path = '/api/v1/mobile/agent/auth';
        $user = User::create([
            'name' => 'Recovery test', 'email' => 'recovery@example.test',
            'password' => Hash::make('before-reset'), 'role' => 4,
            'verified' => true, 'responsible_mobile' => '+260970000000',
        ]);
        $identifier = ['identifier' => $user->email];
        $body = $identifier + ['code' => '123456', 'password' => 'after-reset', 'password_confirmation' => 'after-reset'];
        config(['mobile_staging.agent' => []]);
        \Illuminate\Support\Facades\Mail::fake();
        $this->postJson($path.'/password/forgot', $identifier)->assertOk();
        \Illuminate\Support\Facades\Mail::assertNothingSent();
        config(['mobile_staging.agent' => [(string) $user->id]]);
        $login = $this->postJson($path.'/login', $identifier + ['password' => 'before-reset'])->assertOk();
        $this->postJson($path.'/password/forgot', $identifier)->assertOk();
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\OTPMail::class);
        \Illuminate\Support\Facades\Cache::put('portal-password-challenge:'.$user->id, [
            'hash' => Hash::make('123456'), 'attempts' => 0, 'expires' => now()->addMinutes(10)->timestamp,
        ], 600);
        $this->postJson($path.'/password/reset', $body)->assertOk();
        $this->postJson($path.'/password/reset', $body)->assertStatus(422);
        $this->withToken($login->json('data.access_token'))->getJson($path.'/me')->assertStatus(401);
        $this->assertTrue(Hash::check('after-reset', $user->fresh()->password));
    }

    public function test_allowlisted_admin_cannot_use_mobile_login_or_otp()
    {
        $admin = User::create([
            'name' => 'Admin test', 'email' => 'admin-mobile@example.test',
            'password' => Hash::make('test-only-password'), 'role' => 1,
            'verified' => true, 'responsible_mobile' => '+260970000001',
        ]);
        \Illuminate\Support\Facades\Mail::fake();
        $identifier = ['identifier' => $admin->email];
        foreach (['agent', 'driver'] as $role) {
            config(['mobile_staging.'.$role => [(string) $admin->id]]);
            $path = '/api/v1/mobile/'.$role.'/auth';
            $this->postJson($path.'/login', $identifier + ['password' => 'test-only-password'])->assertStatus(401);
            $this->postJson($path.'/password/forgot', $identifier)->assertOk();
            $this->postJson($path.'/password/reset', $identifier + [
                'code' => '123456', 'password' => 'new-password', 'password_confirmation' => 'new-password',
            ])->assertStatus(422);
        }
        \Illuminate\Support\Facades\Mail::assertNothingSent();
        $this->assertTrue(Hash::check('test-only-password', $admin->fresh()->password));
    }

    public function test_guest_contract()
    {
        foreach (['agent', 'driver'] as $role) {
            $path = '/api/v1/mobile/'.$role.'/auth';
            $this->postJson($path.'/login')->assertStatus(422)->assertJsonValidationErrors(['identifier', 'password']);
            $this->getJson($path.'/me')->assertStatus(401);
        }
        $this->postJson('/api/v1/mobile/admin/auth/login')->assertNotFound();
    }
}
