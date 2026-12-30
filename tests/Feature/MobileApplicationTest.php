<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Cargo\Entities\Branch;
use Modules\Users\Services\MobileAccess;
use Tests\TestCase;

class MobileApplicationTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/mobile/';
    private User $admin;
    private User $user;
    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->identity(1);
        $this->user = $this->identity(4);
        $this->branch = Branch::create(['name' => 'Branch', 'email' => 'branch@example.test',
            'code' => 909, 'user_id' => $this->admin->id]);
        config(['mobile_staging.agent' => [], 'mobile_staging.driver' => []]);
    }

    private function identity(int $role): User
    {
        return User::create(['name' => 'Test user', 'role' => $role, 'verified' => true,
            'email' => uniqid().'@example.test', 'password' => bcrypt('fixture')]);
    }

    private function sessionFor(string $app): string
    {
        return $this->postJson(self::BASE.$app.'/onboarding/session', [
            'identifier' => $this->user->email, 'password' => 'fixture',
        ])->assertOk()->json('data.application_token');
    }

    private function driver(): array
    {
        return ['national_id' => 'private-identity', 'responsible_mobile' => '123456789',
            'responsible_name' => 'Test', 'country_code' => '260'];
    }

    private function approval(): array
    {
        return ['version' => 1, 'decision' => 'approved', 'reason' => 'Private approval',
            'access_version' => 0, 'branch_id' => $this->branch->id, 'confirm_link' => 1];
    }

    private function review(): string
    {
        return route('users.applications.review', DB::table('mobile_applications')->value('id'));
    }

    public function test_driver_draft_review_correction_approval_and_login(): void
    {
        $url = self::BASE.'driver/onboarding/application';
        $token = $this->sessionFor('driver');
        $this->withToken($token)->getJson($url)->assertJsonPath('data.version', 0);
        $this->getJson(self::BASE.'agent/onboarding/application')->assertUnauthorized();
        $this->getJson(self::BASE.'driver/auth/me')->assertUnauthorized();
        $input = ['action' => 'save', 'version' => 0, 'kind' => 'driver', 'details' => [], 'user_id' => $this->admin->id];
        $this->putJson($url, $input)->assertOk()->assertJsonPath('data.status', 'draft');
        $this->putJson($url, $input)->assertStatus(409);
        $input = ['action' => 'submit', 'version' => 1] + $input;
        $this->putJson($url, $input)->assertStatus(422);
        $input['details'] = $this->driver();
        $this->putJson($url, $input)->assertOk()->assertJsonPath('data.version', 2);
        $row = DB::table('mobile_applications')->first();
        $this->assertSame($this->user->id, $row->user_id);
        $this->assertStringNotContainsString('private-identity', $row->payload);
        $this->assertDatabaseCount('drivers', 0);
        $this->actingAs($this->user)->get(route('users.applications'))->assertForbidden();
        $this->postJson($this->review(), $this->approval())->assertForbidden();
        $this->actingAs($this->admin)->get(route('users.applications'))->assertOk()->assertSee('private-identity');
        $this->postJson($this->review(), ['decision' => 'under_review', 'version' => 2, 'reason' => 'Checking'])->assertRedirect();
        $this->postJson($this->review(), ['decision' => 'changes_requested', 'version' => 3, 'reason' => 'Confirm ID'])->assertRedirect();
        $this->getJson($url)->assertJsonPath('data.feedback', 'Confirm ID');
        $this->putJson($url, ['version' => 4] + $input)->assertOk();
        $this->postJson($this->review(), $this->approval())->assertStatus(409);
        $decision = ['version' => 5] + $this->approval();
        $this->postJson($this->review(), ['confirm_link' => null] + $decision)->assertStatus(422);
        $this->postJson($this->review(), $decision)->assertRedirect();
        $this->postJson($this->review(), $decision)->assertStatus(409);
        $this->getJson($url)->assertJsonPath('data.active', true)->assertJsonPath('data.status', 'approved')->assertDontSee('Private approval');
        $this->assertDatabaseCount('mobile_application_events', 6);
        $this->assertDatabaseCount('drivers', 1);
        $this->assertSame(4, (int) $this->user->refresh()->role);
        $this->postJson(self::BASE.'driver/auth/login', ['identifier' => $this->user->email, 'password' => 'fixture'])->assertOk();
    }

    public function test_partner_grant_does_not_create_staff_or_driver_permissions(): void
    {
        $url = self::BASE.'agent/onboarding/application';
        $this->withToken($this->sessionFor('agent'));
        $input = ['action' => 'submit', 'version' => 0, 'kind' => 'partner',
            'details' => ['organization' => 'Agency', 'partner_reference' => 'ABC']];
        $this->putJson($url, ['details' => ['role' => 1] + $input['details']] + $input)->assertStatus(422);
        $this->putJson($url, $input)->assertOk();
        $this->actingAs($this->admin)->postJson($this->review(), $this->approval())->assertRedirect();
        $this->assertDatabaseCount('staffs', 0);
        $access = app(MobileAccess::class);
        $this->assertNull($access->version($this->user, 'driver'));
        $this->assertNotNull($access->version($this->user, 'agent'));
        $this->branch->forceFill(['is_archived' => 1])->save();
        $this->assertNull($access->version($this->user, 'agent'));
    }

    public function test_staff_claim_does_not_provision_staff_and_manual_grant_closes_request(): void
    {
        $url = self::BASE.'agent/onboarding/application';
        $this->withToken($this->sessionFor('agent'))->putJson($url, ['action' => 'submit', 'version' => 0,
            'kind' => 'staff', 'details' => ['staff_reference' => 'ABC']])->assertOk();
        $this->actingAs($this->admin)->postJson($this->review(), $this->approval())->assertStatus(422);
        $this->assertDatabaseCount('mobile_access_events', 0);
        $this->post(route('users.mobile-access.store', [$this->user->id, 'agent']), [
            'action' => 'grant', 'version' => 0, 'partner_organization' => 'Agency',
        ] + $this->approval())->assertRedirect();
        $this->getJson($url)->assertJsonPath('data.active', true)->assertJsonPath('data.status', 'provisioned');
        $this->postJson($this->review(), $this->approval())->assertStatus(409);
    }

    public function test_withdrawal_logout_and_password_rotation(): void
    {
        $url = self::BASE.'driver/onboarding/application';
        $this->withToken($this->sessionFor('driver'))->putJson($url, ['action' => 'submit', 'version' => 0,
            'kind' => 'driver', 'details' => $this->driver()])->assertOk();
        $this->putJson($url, ['action' => 'withdraw', 'version' => 1])->assertJsonPath('data.status', 'withdrawn');
        $this->deleteJson(self::BASE.'driver/onboarding/session')->assertNoContent();
        $this->getJson($url)->assertUnauthorized();
        $this->withToken($this->sessionFor('driver'));
        $this->user->update(['password' => bcrypt('different')]);
        $this->getJson($url)->assertUnauthorized();
    }

    public function test_rejection_resubmission_and_expiry_do_not_issue_operational_access(): void
    {
        $url = self::BASE.'driver/onboarding/application';
        $this->withToken($this->sessionFor('driver'));
        $input = ['action' => 'submit', 'version' => 0, 'kind' => 'driver', 'details' => $this->driver()];
        $this->putJson($url, $input)->assertOk();
        $this->actingAs($this->admin)->postJson($this->review(), [
            'version' => 1, 'decision' => 'rejected', 'reason' => 'Invalid details',
        ])->assertRedirect();
        $this->getJson($url)->assertJsonPath('data.status', 'rejected');
        $this->putJson($url, ['version' => 2] + $input)->assertJsonPath('data.version', 3);
        $this->travel(31)->minutes();
        $this->getJson($url)->assertUnauthorized();
        $this->assertDatabaseCount('mobile_access_events', 0);
    }

    public function test_only_verified_non_admin_identities_can_start_applications(): void
    {
        $url = self::BASE.'agent/onboarding/session';
        $this->user->update(['verified' => false]);
        foreach ([$this->admin, $this->user] as $user) {
            $this->postJson($url, ['identifier' => $user->email, 'password' => 'fixture'])->assertUnauthorized();
        }
    }

    public function test_registration_is_invite_bound_single_use_and_has_no_grant(): void
    {
        $email = 'qa@staging.example.test';
        $invite = Str::random(64);
        $input = compact('email', 'invite') + ['name' => 'QA', 'password' => Str::random(16), 'role' => 1];
        $url = self::BASE.'driver/onboarding/register';
        $this->postJson($url, $input)->assertForbidden();
        config(['mobile_staging.application_invites' => ['driver' => [$email => hash('sha256', $invite)]]]);
        $this->postJson(self::BASE.'agent/onboarding/register', $input)->assertForbidden();
        $token = $this->postJson($url, $input)->assertOk()->json('data.application_token');
        $this->postJson($url, $input)->assertStatus(409);
        $this->assertDatabaseHas('users', ['email' => $email, 'role' => 6]);
        $this->postJson(route('login.request'), ['email' => $email, 'password' => $input['password']])->assertStatus(422);
        $this->assertGuest();
        $this->withToken($token)->getJson(self::BASE.'driver/onboarding/application')->assertJsonPath('data.active', false);
        $this->postJson(self::BASE.'driver/auth/login', ['identifier' => $email] + $input)->assertUnauthorized();
    }
}
