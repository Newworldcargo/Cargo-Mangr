<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Modules\CustomerPortalApi\Services\Portal\PortalPasswordChallenge;
use Modules\CustomerPortalApi\Services\Portal\StagingOtp;
use Tests\TestCase;

class AccountOtpDeliveryTest extends TestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->detectEnvironment(fn () => 'staging');
        config([
            'app.debug' => false, 'app.url' => 'https://staging.newworldcargo.com',
            'mail.driver' => 'log', 'cache.default' => 'array',
            'mobile_staging.otp_users' => [42 => 'account@example.test'],
            'mobile_staging.smtp' => [
                'host' => 'smtp.example.test', 'username' => 'test', 'password' => 'test',
                'port' => 587, 'from' => 'sender@example.test', 'to' => 'obsolete@example.test',
            ],
        ]);
        $this->user = (new User())->forceFill(['id' => 42, 'role' => 4, 'verified' => true,
            'email' => 'account@example.test']);
    }

    public function test_codes_only_target_the_enrolled_address_with_customer_facing_copy(): void
    {
        foreach (['password reset', 'application verification', 'account verification'] as $purpose) {
            $message = StagingOtp::message($this->user, '123456', $purpose);
            $this->assertSame([$this->user->email], array_keys($message->getTo()));
            $this->assertEmpty($message->getCc());
            $this->assertEmpty($message->getBcc());
            $this->assertStringContainsString('123456', $message->getBody());
            $this->assertStringNotContainsString('staging', strtolower($message->getSubject().$message->getBody().implode($message->getFrom())));
        }
    }

    public function test_changed_address_cannot_receive_a_code(): void
    {
        $this->user->email = 'unapproved@example.test';
        $this->expectException(\RuntimeException::class);
        StagingOtp::message($this->user, '123456', 'password reset');
    }

    public function test_previous_shared_mailbox_code_cannot_reset_account(): void
    {
        $key = 'staging-recovery:42:'.hash('sha256', 'account@example.test|obsolete@example.test');
        Cache::put($key, ['hash' => Hash::make('123456'), 'expires' => time()+600, 'attempts' => 0], 600);
        $this->assertFalse(app(PortalPasswordChallenge::class)->consume($this->user, '123456'));
    }
}
