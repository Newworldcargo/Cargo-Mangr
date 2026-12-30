<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Cargo\Entities\Branch;
use Modules\Users\Services\MobileAccess;
use Modules\Users\Services\ApplicantEmail;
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

    private const PHONE = '+260977123456';

    private function sessionFor(string $app, bool $verify = true): string
    {
        $token = $this->postJson(self::BASE.$app.'/onboarding/session', [
            'identifier' => $this->user->email, 'password' => 'fixture',
        ])->assertOk()->json('data.application_token');
        if ($verify) {
            $this->verify($app, $token);
        }
        return $token;
    }

    private function verify(string $app, string $token): void
    {
        config(['app.debug' => false, 'mobile_staging.verify' => [
            'account' => 'fake', 'token' => 'fake', 'service' => 'VA'.str_repeat('a', 32),
            'recipients' => [$this->user->id => self::PHONE],
        ]]);
        $this->withToken($token);
        Http::fake(function ($request) {
            $send = str_ends_with($request->url(), '/Verifications');
            if ($send) {
                $this->assertSame(self::PHONE, $request['To']);
            } else {
                $this->assertSame('fake-sid', $request['VerificationSid']);
            }
            return Http::response(['status' => $send || $request['Code'] !== '123456' ? 'pending' : 'approved',
                'sid' => 'fake-sid', 'to' => self::PHONE]);
        });
        $base = self::BASE.$app.'/onboarding/phone/';
        $this->postJson($base.'send', ['phone' => self::PHONE])->assertNoContent();
        $this->postJson($base.'check', ['phone' => self::PHONE, 'code' => '000000'])->assertStatus(422);
        $this->postJson($base.'check', ['phone' => self::PHONE, 'code' => '123456'])->assertNoContent();
    }

    private function driver(): array
    {
        return ['national_id' => 'private-identity', 'responsible_mobile' => '977123456',
            'applicant_phone' => self::PHONE, 'licence_number' => 'TEST', 'licence_class' => 'B',
            'licence_expiry' => today()->addYear()->toDateString(), 'fleet_reference' => 'QA',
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
            'details' => ['organization' => 'Agency', 'partner_reference' => 'ABC',
                'applicant_phone' => self::PHONE, 'national_id' => 'QA', 'service_area' => 'Lusaka', 'business_premises' => 'Office']];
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
            'kind' => 'staff', 'details' => ['staff_reference' => 'ABC', 'applicant_phone' => self::PHONE,
                'national_id' => 'QA', 'service_area' => 'Lusaka']])->assertOk();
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
        $this->withToken($this->sessionFor('driver', false));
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

    public function test_phone_is_required_bound_to_session_and_number_and_rate_limited(): void
    {
        $base = self::BASE.'driver/onboarding/';
        $token = $this->sessionFor('driver', false);
        $input = ['version' => 0, 'action' => 'submit', 'kind' => 'driver', 'details' => $this->driver()];
        $this->withToken($token)->putJson($base.'application', $input)->assertJsonValidationErrors('details.applicant_phone');
        $this->postJson($base.'phone/send', ['phone' => '12345'])->assertStatus(422);
        $this->postJson($base.'phone/send', ['phone' => self::PHONE])->assertStatus(503);
        $this->verify('driver', $token);
        $this->postJson($base.'phone/send', ['phone' => self::PHONE])->assertStatus(429);
        $this->postJson($base.'phone/check', ['phone' => self::PHONE, 'code' => '123456'])->assertStatus(422);
        $this->postJson($base.'phone/send', ['phone' => '+260977123457'])->assertStatus(503);
        Http::assertSentCount(3);
        $this->withToken($this->sessionFor('driver', false))->putJson($base.'application', $input)->assertStatus(422);
        $input['details']['applicant_phone'] = '+260977123457';
        $this->withToken($token)->putJson($base.'application', $input)->assertStatus(422);
    }

    public function test_owner_phone_licence_and_vehicle_validation(): void
    {
        $url = self::BASE.'driver/onboarding/application';
        $this->withToken($this->sessionFor('driver'));
        $input = ['version' => 0, 'action' => 'submit', 'kind' => 'driver'];
        foreach (['abc123456', '012345678', '12345', '9771234567'] as $bad) {
            $this->putJson($url, $input + ['details' => ['responsible_mobile' => $bad] + $this->driver()])
                ->assertJsonValidationErrors('details.responsible_mobile');
        }
        $details = $this->driver();
        unset($details['fleet_reference']);
        $this->putJson($url, $input + ['details' => $details])->assertJsonValidationErrors('details.vehicle_registration');
        $details += ['vehicle_registration' => 'ABC', 'vehicle_type' => 'Van'];
        $this->putJson($url, $input + ['details' => ['licence_expiry' => '2020-01-01'] + $details])
            ->assertJsonValidationErrors('details.licence_expiry');
        $this->putJson($url, $input + ['details' => $details])->assertOk()->assertJsonPath('data.phone_verified', true);
        $this->travel(370)->days();
        $this->actingAs($this->admin)->postJson($this->review(), $this->approval())->assertStatus(422);
        $this->assertDatabaseCount('drivers', 0);
    }

    public function test_private_documents_are_versioned_and_only_downloadable_during_review(): void
    {
        $base = self::BASE.'driver/onboarding/';
        $this->withToken($this->sessionFor('driver'));
        $this->putJson($base.'application', ['action' => 'save', 'version' => 0, 'kind' => 'driver', 'details' => []])->assertOk();
        $file = UploadedFile::fake()->image('identity.png', 10, 10);
        $data = ['kind' => 'identity', 'version' => 1];
        $this->postJson($base.'documents', ['file' => UploadedFile::fake()->createWithContent('fake.png', 'plain text')] + $data)
            ->assertStatus(422);
        $this->postJson($base.'documents', ['file' => $file] + $data)->assertOk()->assertJsonPath('data.documents', ['identity']);
        $this->deleteJson($base.'documents', $data)->assertStatus(409);
        $this->deleteJson($base.'documents', ['version' => 2] + $data)->assertOk()->assertJsonPath('data.documents', []);
        $this->postJson($base.'documents', ['version' => 3, 'file' => $file] + $data)->assertOk();
        $this->assertStringNotContainsString($file->get(), DB::table('mobile_application_documents')->value('ciphertext'));
        $url = route('users.applications.document', [DB::table('mobile_applications')->value('id'), 'identity']);
        $this->actingAs($this->admin)->get($url)->assertNotFound();
        $this->putJson($base.'application', ['action' => 'submit', 'version' => 4, 'kind' => 'driver', 'details' => $this->driver()])->assertOk();
        $this->deleteJson($base.'documents', ['version' => 5] + $data)->assertStatus(409);
        $this->actingAs($this->user)->get($url)->assertForbidden();
        $this->assertSame($file->get(), $this->actingAs($this->admin)->get($url)->assertOk()->getContent());
    }

    public function test_email_can_replace_sms_without_verifying_the_phone(): void
    {
        $mailer = new class extends ApplicantEmail {
            public string $otp;
            protected function deliver(User $user, string $code): void
            {
                $this->otp = $code;
            }
        };
        app()->instance(ApplicantEmail::class, $mailer);
        $url = self::BASE.'driver/onboarding/';
        $this->withToken($this->sessionFor('driver', false));
        $this->postJson($url.'email/send')->assertNoContent();
        $this->postJson($url.'email/send')->assertStatus(429);
        $this->postJson($url.'email/check', ['code' => '000000'])->assertStatus(422);
        $this->postJson($url.'email/check', ['code' => $mailer->otp])->assertNoContent();
        $this->postJson($url.'email/check', ['code' => $mailer->otp])->assertStatus(422);
        $input = ['version' => 0, 'action' => 'submit', 'kind' => 'driver', 'details' => $this->driver()];
        $this->putJson($url.'application', $input)->assertOk()
            ->assertJsonPath('data.email_confirmed', true)->assertJsonPath('data.phone_verified', false);
        $this->assertDatabaseCount('mobile_access_events', 0);
        $this->actingAs($this->admin)->postJson($this->review(), $this->approval())->assertRedirect();
        $this->assertNotNull(app(MobileAccess::class)->version($this->user, 'driver'));
        $this->assertNull($this->user->refresh()->email_verified_at);
        $this->assertNull(DB::table('mobile_applications')->value('phone_verified_at'));
    }

    public function test_staging_admits_only_provisioned_database_customers(): void
    {
        $this->app->detectEnvironment(fn () => 'staging');
        config(['app.debug' => false, 'app.url' => 'https://staging.newworldcargo.com',
            'mail.driver' => 'log', 'cache.default' => 'file', 'mobile_staging.otp_users' => []]);
        $url = self::BASE.'driver/onboarding/session';
        $input = ['identifier' => $this->user->email, 'password' => 'fixture'];
        $this->postJson($url, $input)->assertUnauthorized();
        config(['mobile_staging.otp_users' => [$this->user->id => $this->user->email]]);
        $this->assertTrue(\Modules\CustomerPortalApi\Services\Portal\StagingOtp::customer($this->user));
        $this->assertFalse(\Modules\CustomerPortalApi\Services\Portal\StagingOtp::customer($this->admin));
        $token = $this->postJson($url, $input)->assertOk()->json('data.application_token');
        $this->withToken($token)->getJson(self::BASE.'driver/onboarding/application')
            ->assertOk()->assertJsonPath('data.verification_channels', ['email']);
        $this->deleteJson($url)->assertNoContent();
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
