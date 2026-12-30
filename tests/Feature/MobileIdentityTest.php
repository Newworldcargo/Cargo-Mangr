<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Modules\Cargo\Entities\Branch;
use Modules\Cargo\Entities\Client;
use Modules\CustomerPortalApi\Services\Portal\PortalPasswordChallenge;
use Modules\Users\Services\MobileAccess;
use Tests\TestCase;

class MobileIdentityTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private User $admin;
    private const APPS = ['customer', 'agent', 'driver'];
    private const PHONE = '+260970000000';

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->detectEnvironment(fn () => 'staging');
        $this->admin = User::create(['role' => 1, 'verified' => true, 'name' => 'Admin',
            'email' => 'admin@example.test', 'password' => bcrypt('administrator')]);
        $this->user = User::create(['role' => 4, 'verified' => true, 'name' => 'Customer',
            'email' => 'person@example.test', 'password' => bcrypt('original-password')]);
        config(['app.debug' => false, 'app.url' => 'https://staging.newworldcargo.com',
            'mail.driver' => 'log', 'cache.stores.isolated' => ['driver' => 'array'],
            'cache.default' => 'isolated', 'mobile_staging.otp_users' => [$this->user->id => $this->user->email]]);
        Client::create(['name' => 'Customer', 'email' => $this->user->email, 'user_id' => $this->user->id,
            'code' => 871, 'responsible_mobile' => self::PHONE, 'is_archived' => 0]);
        $branch = Branch::create(['name' => 'Depot', 'email' => 'depot@example.test', 'code' => 881,
            'user_id' => $this->admin->id]);
        $input = ['branch_id' => $branch->id, 'action' => 'grant', 'version' => 0,
            'reason' => 'Test approval', 'confirm_link' => 1];
        $access = app(MobileAccess::class);
        $access->decide($this->admin, $this->user->id, 'agent', $input + ['partner_organization' => 'Partner']);
        $access->decide($this->admin, $this->user->id, 'driver', $input + ['responsible_mobile' => '970000000',
            'country_code' => '260', 'responsible_name' => 'Customer', 'national_id' => 'test-only']);
        $this->withHeader('X-NWC-Mobile-Client', '1');
    }

    private function path(string $app): string
    {
        return $app === 'customer' ? '/api/v1/auth' : "/api/v1/mobile/$app/auth";
    }

    private function sessions(string $password): array
    {
        $tokens = [];
        foreach (self::APPS as $app) {
            $login = $this->postJson($this->path($app).'/login', [
                'identifier' => $app === 'driver' ? self::PHONE : strtoupper($this->user->email),
                'password' => $password,
            ])->assertOk();
            $tokens[$app] = $login->json($app === 'customer' ? 'meta.mobileSession.token' : 'data.access_token');
        }
        return $tokens;
    }

    private function checkSessions(array $tokens, array $active): void
    {
        foreach ($tokens as $app => $token) {
            $path = $app === 'customer' ? '/api/v1/session' : $this->path($app).'/me';
            $this->withToken($token)->getJson($path)->assertStatus(in_array($app, $active, true) ? 200 : 401);
        }
    }

    public static function apps(): array
    {
        return array_map(fn ($app) => [$app], self::APPS);
    }

    /** @dataProvider apps */
    public function test_reset_from_each_app_rotates_one_password_and_invalidates_every_old_session(string $app): void
    {
        $challenge = new class extends PortalPasswordChallenge {
            public array $sent = [];
            protected function sendStaging(User $user, string $code): void
            {
                $this->sent[] = [$user->email, $code];
            }
        };
        app()->instance(PortalPasswordChallenge::class, $challenge);
        $tokens = $this->sessions('original-password');
        $this->checkSessions($tokens, self::APPS);
        $path = $this->path($app).'/password';
        $id = ['identifier' => self::PHONE];
        $this->postJson($path.'/forgot', $id)->assertOk();
        $this->postJson($path.'/forgot', $id)->assertOk();
        $this->assertCount(1, $challenge->sent);
        $this->assertSame($this->user->email, $challenge->sent[0][0]);
        $body = $id + ['code' => $challenge->sent[0][1], 'password' => 'replacement-password',
            'password_confirmation' => 'replacement-password'];
        $this->postJson($path.'/reset', $body)->assertOk();
        $this->postJson($path.'/reset', $body)->assertStatus(422);
        $this->checkSessions($tokens, []);
        foreach (self::APPS as $role) {
            $this->postJson($this->path($role).'/login', $id + ['password' => 'original-password'])->assertUnauthorized();
        }
        $this->travel(61)->seconds(); // Agent and Driver share the login rate limit.
        $this->checkSessions($this->sessions('replacement-password'), self::APPS);
        $this->assertSame($this->admin->password, $this->admin->fresh()->password);
    }

    public function test_device_sessions_survive_cache_loss_and_logout_is_local(): void
    {
        $tokens = $this->sessions('original-password');
        Cache::flush();
        $this->checkSessions($tokens, self::APPS);
        $this->withToken($tokens['agent'])->postJson($this->path('agent').'/logout')->assertNoContent();
        $this->checkSessions($tokens, ['customer', 'driver']);
    }

    public function test_outstanding_recovery_code_does_not_survive_a_password_change(): void
    {
        $challenge = new class extends PortalPasswordChallenge {
            public string $code;
            protected function sendStaging(User $user, string $code): void
            {
                $this->code = $code;
            }
        };
        $challenge->send($this->user);
        $this->user->update(['password' => bcrypt('changed-by-owner')]);
        $this->assertFalse($challenge->consume($this->user->fresh(), $challenge->code));
    }

    private function google(string $app, array $overrides = []): array
    {
        $client = $app.'.apps.googleusercontent.com';
        config(['mobile_staging.google_clients.'.$app => $client]);
        $url = "/api/v1/mobile/$app/auth/google";
        $nonce = $this->getJson($url)->assertOk()->assertJsonPath('data.clientId', $client)->json('data.nonce');
        static $key;
        if (!$key) {
            $key = openssl_pkey_new(['private_key_bits' => 2048]);
        }
        \Illuminate\Support\Facades\Http::fake([
            'https://www.googleapis.com/oauth2/v1/certs' => \Illuminate\Support\Facades\Http::response([
                'mobile-key' => openssl_pkey_get_details($key)['key'],
            ]),
        ]);
        $credential = \Firebase\JWT\JWT::encode(array_replace([
            'iss' => 'https://accounts.google.com', 'aud' => $client, 'nonce' => $nonce,
            'iat' => time(), 'exp' => time() + 120, 'sub' => 'mobile-test-subject',
            'email' => $this->user->email, 'email_verified' => true,
        ], $overrides), $key, 'RS256', 'mobile-key');
        return [$url, compact('nonce', 'credential')];
    }

    public function test_google_link_requires_password_then_issues_three_separate_sessions(): void
    {
        [$url, $body] = $this->google('customer');
        $this->postJson($url, $body)->assertForbidden();
        [$url, $body] = $this->google('customer');
        $this->postJson($url, $body + ['link' => true, 'password' => 'wrong'])->assertForbidden();
        $this->assertDatabaseCount('staging_mobile_google_links', 0);
        foreach (self::APPS as $app) {
            [$url, $body] = $this->google($app);
            if ($app === 'customer') {
                $body += ['link' => true, 'password' => 'original-password'];
            }
            $response = $this->postJson($url, $body)->assertOk();
            $tokens[$app] = $response->json($app === 'customer' ? 'meta.mobileSession.token' : 'data.access_token');
        }
        $this->assertGuest('web');
        $this->checkSessions($tokens, self::APPS);
        $this->assertDatabaseCount('staging_mobile_google_links', 1);
        $this->assertSame($this->user->provider_id, $this->user->fresh()->provider_id);
        $this->assertSame($this->user->password, $this->user->fresh()->password);
    }

    public function test_google_rejects_bad_audience_reuse_wrong_app_and_different_subject(): void
    {
        [$url, $body] = $this->google('agent', ['aud' => 'other']);
        $this->postJson($url, $body)->assertUnauthorized();
        [$other] = $this->google('driver');
        [$url, $body] = $this->google('agent');
        $this->postJson($other, $body)->assertUnauthorized();
        $link = ['link' => true, 'password' => 'original-password'];
        $this->postJson($url, $body + $link)->assertOk();
        $this->postJson($url, $body)->assertUnauthorized();
        [$url, $body] = $this->google('agent', ['sub' => 'other']);
        $this->postJson($url, $body + $link)->assertForbidden();
    }

    public function test_google_respects_revocation_and_cannot_link_administrator(): void
    {
        $access = app(MobileAccess::class);
        $access->decide($this->admin, $this->user->id, 'driver', [
            'version' => $access->latest($this->user->id, 'driver')->id,
            'action' => 'revoke', 'reason' => 'Ended assignment',
        ]);
        [$url, $body] = $this->google('driver');
        $this->postJson($url, $body + ['link' => true, 'password' => 'original-password'])->assertForbidden();
        [$url, $body] = $this->google('customer', ['email' => $this->admin->email]);
        $this->postJson($url, $body + ['link' => true, 'password' => 'administrator'])->assertForbidden();
        $this->assertDatabaseCount('staging_mobile_google_links', 0);
        config(['mobile_staging.google_clients.customer' => '']);
        $this->getJson($url)->assertStatus(503);
        $this->app->detectEnvironment(fn () => 'production');
        $this->getJson($url)->assertNotFound();
    }
}
