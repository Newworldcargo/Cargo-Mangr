<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Modules\Cargo\Entities\Client;
use Modules\Cargo\Entities\Shipment;
use Modules\CustomerPortalApi\Models\StagingCustomerCredential;
use Modules\CustomerPortalApi\Services\Portal\PortalPasswordChallenge;
use Modules\CustomerPortalApi\Services\Portal\StagingOtp;
use Tests\TestCase;

class CustomerProfileLoginTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Client $client;
    private PortalPasswordChallenge $challenge;
    private const AUTH = '/api/v1/auth/';
    private const LOGIN = ['identifier' => 'OWNER@example.test'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->detectEnvironment(fn () => 'staging');
        config(['app.debug' => false, 'app.url' => 'https://staging.newworldcargo.com',
            'mail.driver' => 'log', 'cache.default' => 'array', 'mobile_staging.otp_users' => [],
            'mobile_staging.smtp' => ['from' => 'sender@example.test','host' => 'smtp.example.test',
                'port' => 587, 'username' => 'test', 'password' => 'test']]);
        $this->owner = User::create(['name' => 'Admin', 'role' => 1, 'verified' => true,
            'email' => 'owner@example.test', 'password' => Hash::make('admin-secret')]);
        $this->owner->forceFill(['email_verified_at' => now(), 'remember_token' => 'unchanged'])->save();
        $this->client = Client::create(['name' => 'Customer Profile', 'email' => $this->owner->email,
            'user_id' => $this->owner->id, 'is_archived' => 0, 'code' => 987,
            'responsible_mobile' => '+260970000000']);
        $this->challenge = new class extends PortalPasswordChallenge {
            public array $messages = [];
            protected function sendProfile(StagingCustomerCredential $user, string $code): void
            {
                $message = StagingOtp::message($user, $code, 'password reset');
                $this->messages[] = [array_keys($message->getTo()), $code];
            }
            protected function sendStaging(User $user, string $code): void
            {
                $this->messages[] = [[$user->email], $code];
            }
        };
        app()->instance(PortalPasswordChallenge::class, $this->challenge);
        $this->withHeader('X-NWC-Mobile-Client', '1');
    }

    private function enroll(): void
    {
        DB::table('staging_customer_credentials')->insert(['id' => $this->owner->id,
            'client_id' => $this->client->id, 'email' => $this->owner->email]);
    }

    private function reset(string $new): void
    {
        $this->postJson(self::AUTH.'password/forgot', self::LOGIN)->assertOk();
        [$to, $code] = $this->challenge->messages[count($this->challenge->messages)-1];
        $this->assertSame([$this->owner->email], $to);
        $data = self::LOGIN + ['code' => $code, 'password' => $new, 'password_confirmation' => $new];
        $this->postJson(self::AUTH.'password/reset', $data)->assertOk();
        $this->postJson(self::AUTH.'password/reset', $data)->assertStatus(422);
    }

    private function login(string $password): array
    {
        return $this->postJson(self::AUTH.'login', self::LOGIN + compact('password'))->assertOk()
            ->assertJsonPath('data.firstName', 'Customer')->json('meta.mobileSession');
    }

    public function test_linked_customer_session_is_client_scoped_without_web_access(): void
    {
        $this->enroll();
        $this->reset('customer-secret');
        $limited = $this->login('customer-secret');
        config(['mobile_staging.linked_client_id' => $this->client->id,
            'mobile_realtime.secret'=>str_repeat('s', 32), 'mobile_realtime.key'=>str_repeat('k', 32)]);
        $this->withToken($limited['token'])->getJson('/api/v1/shipments')->assertForbidden();
        $session = $this->login('customer-secret');
        $this->withToken($session['token']);
        foreach (['profile','reference-data','shipments','wallet','wallet/transactions','payment-methods','bookings',
            'invoices','notifications','notifications/preferences','recipients','saved-places','shipment-drafts',
            'mobile/customer/dashboard'] as $path) {
            $this->getJson('/api/v1/'.$path)->assertOk();
            $this->assertGuest('web');
        }
        $this->getJson('/api/v1/profile')->assertJsonPath('data.firstName','Customer');
        $this->getJson('/api/v1/account/settings')->assertForbidden();
        $this->getJson('/api/v1/mobile/driver/dashboard')->assertUnauthorized();
        $this->postJson('/api/v1/shipment-drafts')->assertStatus(419);
        $this->postJson('/api/v1/mobile/customer/realtime/token')->assertStatus(419);
        $this->withHeader('X-CSRF-Token', $session['csrfToken']);
        $this->postJson('/api/v1/mobile/customer/realtime/token')->assertOk();
        $this->patchJson('/api/v1/profile',['firstName'=>'Changed'])->assertForbidden();
        $this->postJson('/api/v1/shipment-drafts',['payload'=>['service'=>'local']])->assertCreated();
        $this->assertDatabaseHas('customer_portal_shipment_drafts',['client_id'=>$this->client->id]);
        $draft = DB::table('customer_portal_shipment_drafts')->sole();
        $other = $this->client->replicate();
        $other->user_id = User::create(['name'=>'Other','email'=>'second@example.test', 'role'=>4,
            'password'=>bcrypt('other-secret')])->id;
        $other->email = 'second@example.test';
        $other->code = 988;
        $other->save();
        $shipment = Shipment::create([
            'client_id'=>$this->client->id, 'code'=>'PAY-SUMMARY', 'status_id'=>Shipment::SAVED_STATUS,
            'type'=>Shipment::DROPOFF, 'shipping_date'=>now()->toDateString(),
            'client_phone'=>$this->client->responsible_mobile, 'from_country_id'=>1, 'from_state_id'=>1,
            'to_country_id'=>1, 'to_state_id'=>1,
        ]);
        $path = "/api/v1/shipments/{$shipment->id}/payments";
        $this->withToken($limited['token'])->getJson($path)->assertForbidden();
        $this->withToken($session['token'])->getJson($path)->assertOk()->assertJsonStructure(['data'=>['remaining','status']]);
        $this->postJson($path.'/checkout')->assertForbidden();
        $shipment->update(['client_id'=>$other->id]);
        $this->getJson($path)->assertNotFound();
        $this->assertGuest('web');

        DB::table('customer_portal_shipment_drafts')->where('id', $draft->id)->update(['client_id'=>$other->id]);
        $this->getJson('/api/v1/shipment-drafts/'.$draft->id)->assertNotFound();
        $this->deleteJson('/api/v1/shipment-drafts/'.$draft->id)->assertNotFound();
        $this->assertSame('Admin', $this->owner->refresh()->name);
        config(['mobile_staging.linked_client_id'=>null]);
        $this->getJson('/api/v1/shipments')->assertUnauthorized();
        config(['mobile_staging.linked_client_id'=>$this->client->id]);
        $this->postJson(self::AUTH.'logout')->assertNoContent();
        $this->getJson('/api/v1/mobile/customer/dashboard')->assertUnauthorized();
        $this->assertGuest('web');
    }

    public function test_linked_customer_cancel_checks_csrf_and_reaches_owned_booking_lookup(): void
    {
        $this->enroll();
        $this->reset('customer-secret');
        config(['mobile_staging.linked_client_id' => $this->client->id]);
        $session = $this->login('customer-secret');
        $this->withToken($session['token']);
        $this->postJson('/api/v1/bookings/1/cancel')->assertStatus(419);
        $this->withHeader('X-CSRF-Token', $session['csrfToken']);
        $this->postJson('/api/v1/bookings/999999/cancel')->assertNotFound();
        $this->postJson('/api/v1/bookings/999999/cancellation-feedback', ['reasons'=>['courier_requested']])
            ->assertNotFound();
        $this->assertGuest('web');
    }

    public function test_customer_only_enrollment_is_scoped_and_revocable(): void
    {
        $this->owner->forceFill(['email_verified_at'=>null])->save();
        $before = $this->owner->refresh()->getRawOriginal();
        $this->enroll();
        $key = $this->owner->id.':'.$this->client->id;
        config(['mobile_staging.linked_client_id'=>987654,
            'mobile_staging.customer_enrollments'=>[$key=>'other@example.test']]);
        $this->assertNull(StagingCustomerCredential::resolve($this->owner));
        config(['mobile_staging.customer_enrollments'=>[$key=>$this->owner->email]]);
        $legacy = new StagingCustomerCredential();
        $legacy->client_id = 987654;
        $this->assertTrue($legacy->linked());
        StagingCustomerCredential::resolve($this->owner)->setCustomerPassword('customer-secret');
        $this->postJson(self::AUTH.'login', self::LOGIN + ['password'=>'admin-secret'])->assertUnauthorized();
        $session = $this->login('customer-secret');
        $this->withToken($session['token'])->getJson('/api/v1/shipments')->assertOk();
        $this->assertGuest('web');
        $this->assertSame($before, $this->owner->refresh()->getRawOriginal());
        config(['mobile_staging.customer_enrollments'=>[]]);
        $this->getJson('/api/v1/session')->assertUnauthorized();
        $this->postJson(self::AUTH.'login', self::LOGIN + ['password'=>'customer-secret'])->assertUnauthorized();
    }

    public function test_reset_and_login_never_use_admin_password_or_web_guard(): void
    {
        $this->enroll();
        $before = $this->owner->refresh()->getRawOriginal();
        $this->postJson(self::AUTH.'login', self::LOGIN + ['password'=>'admin-secret'])->assertUnauthorized();
        $this->reset('customer-secret');
        $this->assertFalse(StagingOtp::approved($this->owner));
        $session = $this->login('customer-secret');
        $this->assertGuest('web');
        $this->withToken($session['token'])->getJson('/api/v1/session')->assertOk()
            ->assertJsonPath('data.id', (string) $this->owner->id);
        $this->assertGuest('web');
        $this->getJson('/api/v1/shipments')->assertForbidden();
        $this->postJson(self::AUTH.'logout')->assertStatus(419);
        $this->withHeader('X-CSRF-Token', $session['csrfToken'])->postJson(self::AUTH.'logout')->assertNoContent();
        $this->getJson('/api/v1/session')->assertUnauthorized();
        $this->assertSame($before, $this->owner->refresh()->getRawOriginal());
        $this->assertDatabaseCount('customer_portal_bff_sessions', 0);
    }

    public function test_change_and_reset_revoke_only_customer_tokens(): void
    {
        $this->enroll();
        $this->reset('first-password');
        $one = $this->login('first-password');
        $two = $this->login('first-password');
        $this->withToken($one['token'])->withHeader('X-CSRF-Token',$one['csrfToken'])
            ->postJson(self::AUTH.'password/change',['currentPassword'=>'first-password','nextPassword'=>'second-password'])->assertOk();
        foreach ([$one,$two] as $session) {
            $this->withToken($session['token'])->getJson('/api/v1/session')->assertUnauthorized();
        }
        $third = $this->login('second-password');
        $this->travel(65)->seconds();
        $this->reset('third-password');
        $this->withToken($third['token'])->getJson('/api/v1/session')->assertUnauthorized();
        $this->assertTrue(Hash::check('admin-secret',$this->owner->refresh()->password));
    }

    public function test_unenrolled_wrong_email_archived_or_ambiguous_profiles_do_not_send(): void
    {
        $this->postJson(self::AUTH.'password/forgot', self::LOGIN)->assertOk();
        $this->enroll();
        $this->client->update(['email'=>'changed@example.test']);
        $this->postJson(self::AUTH.'password/forgot', self::LOGIN)->assertOk();
        $this->client->update(['email'=>$this->owner->email,'is_archived'=>1]);
        $this->postJson(self::AUTH.'password/forgot', self::LOGIN)->assertOk();
        $this->client->update(['is_archived'=>0]);
        $this->client->replicate()->save();
        $this->postJson(self::AUTH.'password/forgot', self::LOGIN)->assertOk();
        $this->assertSame([], $this->challenge->messages);
    }

    public function test_shared_phone_is_rejected_and_web_cannot_use_customer_password(): void
    {
        $this->enroll();
        User::create(['email'=>'other@example.test','password'=>bcrypt('other-password'),
            'role'=>4,'name'=>'Other','responsible_mobile'=>'0970000000']);
        $this->postJson(self::AUTH.'password/forgot', ['identifier'=>'0970000000'])->assertOk();
        $this->assertSame([], $this->challenge->messages);
        $this->reset('customer-secret');
        $this->withHeader('X-NWC-Mobile-Client','0')->postJson(self::AUTH.'login',
            self::LOGIN + ['password'=>'customer-secret'])->assertUnauthorized();
        $this->withSession(['_token'=>'web-csrf'])->withHeader('X-CSRF-Token','web-csrf')->postJson(route('login.request'), ['email'=>$this->owner->email,'password'=>'customer-secret'])->assertStatus(422);
        $this->assertGuest();
    }

    public function test_profile_code_expires_and_cannot_reset_another_identity(): void
    {
        $this->enroll();
        $other = User::create(['name'=>'Customer Profile', 'email'=>'other@example.test',
            'password'=>bcrypt('other-password'), 'role'=>4, 'verified'=>true]);
        Client::create(['code'=>988, 'user_id'=>$other->id, 'name'=>$other->name,
            'email'=>$other->email, 'is_archived'=>0, 'responsible_mobile'=>'0971111111']);
        config(['mobile_staging.otp_users'=>[$other->id=>$other->email]]);
        $this->postJson(self::AUTH.'password/forgot', self::LOGIN)->assertOk();
        $data = ['code'=>$this->challenge->messages[0][1], 'password'=>'new-password', 'password_confirmation'=>'new-password'];
        $this->postJson(self::AUTH.'password/reset', ['identifier'=>$other->email] + $data)->assertStatus(422);
        $this->travel(11)->minutes();
        $this->postJson(self::AUTH.'password/reset', self::LOGIN + $data)->assertStatus(422);
        $this->assertNull(StagingCustomerCredential::findOrFail($this->owner->id)->password);
        $this->assertTrue(Hash::check('other-password', $other->refresh()->password));
    }

    public function test_session_stops_when_profile_is_archived(): void
    {
        $this->enroll();
        $this->reset('customer-secret');
        $session = $this->login('customer-secret');
        $this->client->update(['is_archived'=>1]);
        $this->withToken($session['token'])->getJson('/api/v1/session')->assertUnauthorized();
    }

    public function test_enrolled_staff_and_drivers_require_active_customer_profile(): void
    {
        foreach ([2,5] as $role) {
            $this->owner->update(['role'=>$role]);
            config(['mobile_staging.otp_users'=>[$this->owner->id=>$this->owner->email]]);
            $this->assertTrue(StagingOtp::customer($this->owner));
            $this->client->update(['is_archived'=>1]);
            $this->assertFalse(StagingOtp::customer($this->owner));
            $this->client->update(['is_archived'=>0]);
        }
    }
}
