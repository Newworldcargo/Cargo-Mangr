<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Modules\Cargo\Entities\Shipment;
use Modules\Cargo\Services\ShipmentOperationAccessService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Modules\Cargo\Entities\Branch;
use Modules\Cargo\Entities\Client;
use Modules\Cargo\Entities\Driver;
use Modules\Cargo\Http\Controllers\DriverController;
use Modules\Cargo\Http\Controllers\ClientController;
use Modules\Cargo\Http\Helpers\UserRegistrationHelper;
use Tests\TestCase;

class SharedIdentityTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private function identity(int $role): User
    {
        return User::create(['name' => 'Fixture', 'role' => $role,
            'email' => uniqid().'@example.test', 'password' => bcrypt('original')]);
    }

    private function profile(User $user, string $class, int $code)
    {
        return $class::create(['name' => 'Fixture', 'code' => $code, 'email' => $user->email,
            'user_id' => $user->id, 'branch_id' => $this->branch->id]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $admin = $this->identity(1);
        $this->actingAs($admin);
        $this->branch = Branch::create(['name' => 'Fixture', 'code' => 1, 'user_id' => $admin->id, 'email' => $admin->email]);
    }

    public function test_edit_keeps_credentials_and_primary_role(): void
    {
        $user = $this->identity(2);
        $user->setRememberToken('existing');
        $user->save();
        foreach ([null, ''] as $password) {
            (new UserRegistrationHelper($user->id))->NewUser(['name' => 'Edited', 'role' => 0, 'password' => $password]);
            $user->refresh();
            $this->assertSame('Edited', $user->name);
            $this->assertSame(2, (int) $user->role);
            $this->assertTrue(Hash::check('original', $user->password));
            $this->assertSame('existing', $user->getRememberToken());
        }
    }

    public function test_standalone_password_change_still_works(): void
    {
        $user = $this->identity(5);
        $old = $user->password;
        (new UserRegistrationHelper($user->id))->NewUser(['password' => 'replacement']);
        $this->assertNotSame($old, $user->refresh()->password);
        $this->assertTrue(Hash::check('replacement', $user->password));
    }

    public function test_mixed_bulk_delete_is_atomic(): void
    {
        $solo = $this->identity(5);
        $shared = $this->identity(5);
        $driver = $this->profile($solo, Driver::class, 11);
        $other = $this->profile($shared, Driver::class, 12);
        $this->profile($shared, Client::class, 13);
        try {
            app(DriverController::class)->multiDestroy(new Request(['ids' => [$driver->id, $other->id]]));
            $this->fail('A shared identity must block the whole batch');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('identity', $e->errors());
        }
        $this->assertDatabaseCount('drivers', 2);
        $this->assertDatabaseHas('users', ['id' => $shared->id]);
        $this->assertDatabaseHas('users', ['id' => $solo->id]);
    }

    public function test_client_delete_cannot_remove_an_internal_login(): void
    {
        $user = $this->identity(0);
        $client = $this->profile($user, Client::class, 14);
        $this->expectException(ValidationException::class);
        app(ClientController::class)->destroy($client->id);
    }

    public function test_dedicated_driver_can_still_be_removed(): void
    {
        $user = $this->identity(5);
        $driver = $this->profile($user, Driver::class, 15);
        app(DriverController::class)->destroy($driver->id);
        $this->assertDatabaseMissing('drivers', ['id' => $driver->id]);
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    }

    public function test_driver_requires_an_active_profile_and_matching_assignment(): void
    {
        $user = $this->identity(5);
        $service = app(ShipmentOperationAccessService::class);
        $shipment = new Shipment();
        $this->assertFalse($service->canOperate($user, $shipment, 'received-shipments'));
        $driver = $this->profile($user, Driver::class, 19);
        $shipment->captain_id = $driver->id + 1;
        $this->assertFalse($service->canOperate($user, $shipment, 'received-shipments'));
        $shipment->captain_id = $driver->id;
        $this->assertTrue($service->canOperate($user, $shipment, 'received-shipments'));
        $this->assertFalse($service->canOperate($user, $shipment, 'manage-dispatch'));
        $driver->update(['is_archived' => 1]);
        $this->assertFalse($service->canOperate($user, $shipment, 'received-shipments'));
    }

    public function test_customer_with_two_profiles_cannot_lose_login_by_deleting_one(): void
    {
        $user = $this->identity(4);
        $client = $this->profile($user, Client::class, 21);
        $this->profile($user, Client::class, 22);
        $this->expectException(ValidationException::class);
        app(ClientController::class)->destroy($client->id);
    }

    public function test_existing_login_is_not_created_from_a_missing_link(): void
    {
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        new UserRegistrationHelper(null);
    }

    public function test_manual_registration_still_sets_the_requested_role_and_hashes_password(): void
    {
        $result = (new UserRegistrationHelper())->NewUser([
            'name' => 'Manual driver', 'role' => 5, 'email' => 'manual@example.test', 'password' => 'original',
        ]);
        $this->assertTrue($result['success']);
        $this->assertSame(5, (int) $result['user']->role);
        $this->assertTrue(Hash::check('original', $result['user']->password));
    }

    public function test_profile_edit_cannot_change_shared_email_or_password(): void
    {
        $user = $this->identity(5);
        $driver = $this->profile($user, Driver::class, 30);
        $this->profile($user, Client::class, 31);
        $original = $user->email;
        foreach ([['email' => 'changed@example.test'], ['password' => 'replacement']] as $change) {
            try {
                UserRegistrationHelper::updateProfile($driver, $change);
                $this->fail('A shared login must be managed separately');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('identity', $e->errors());
            }
        }
        $this->assertSame($original, $user->refresh()->email);
        $this->assertTrue(Hash::check('original', $user->password));
        $result = UserRegistrationHelper::updateProfile($driver, ['email' => $original, 'password' => null]);
        $this->assertTrue($result['success']);
    }

    public function test_dedicated_driver_can_still_update_login_through_profile(): void
    {
        $user = $this->identity(5);
        $driver = $this->profile($user, Driver::class, 33);
        UserRegistrationHelper::updateProfile($driver, ['email' => 'new@example.test', 'password' => 'changed']);
        $this->assertSame('new@example.test', $user->refresh()->email);
        $this->assertTrue(Hash::check('changed', $user->password));
    }

    public function test_archiving_driver_disables_existing_mobile_session(): void
    {
        $user = $this->identity(5);
        $user->update(['verified' => true]);
        $driver = $this->profile($user, Driver::class, 34);
        config(['mobile_staging.driver' => [(string) $user->id]]);
        $path = '/api/v1/mobile/driver/auth';
        $body = ['identifier' => $user->email, 'password' => 'original'];
        $token = $this->postJson($path.'/login', $body)->assertOk()->json('data.access_token');
        $this->withToken($token)->getJson($path.'/me')->assertOk();
        $driver->update(['is_archived' => 1]);
        $this->withToken($token)->getJson($path.'/me')->assertStatus(401);
        $this->postJson($path.'/login', $body)->assertStatus(401);
    }

    public function test_users_screen_cannot_bypass_shared_login_protection(): void
    {
        $user = $this->identity(0);
        $this->profile($user, Client::class, 40);
        $this->expectException(ValidationException::class);
        app(\Modules\Users\Http\Controllers\UsersController::class)->destroy($user->id);
    }

    public function test_branch_cannot_delete_a_linked_administrator(): void
    {
        $this->expectException(ValidationException::class);
        app(\Modules\Cargo\Http\Controllers\BranchController::class)->destroy($this->branch->id);
    }

    public function test_user_removal_still_works_for_internal_only_login(): void
    {
        $user = $this->identity(0);
        app(\Modules\Users\Http\Controllers\UsersController::class)->destroy($user->id);
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    }

    public function test_driver_with_shipment_history_is_retained(): void
    {
        $driver = $this->profile($this->identity(5), Driver::class, 41);
        $shipment = Shipment::create([
            'code' => 'LINKED', 'branch_id' => $this->branch->id, 'captain_id' => $driver->id,
            'status_id' => Shipment::PENDING_STATUS, 'type' => Shipment::DROPOFF, 'shipping_date' => now()->toDateString(),
        ]);
        $this->assertSame($driver->id, (int) $shipment->fresh()->captain_id);
        $this->expectException(ValidationException::class);
        app(DriverController::class)->destroy($driver->id);
    }

    public function test_update_validation_accepts_own_email_but_rejects_another_login(): void
    {
        $driver = $this->profile($this->identity(5), Driver::class, 42);
        foreach (['PUT', 'PATCH'] as $method) {
            $request = \Modules\Cargo\Http\Requests\DriverRequest::create('/driver', $method);
            $route = new \Illuminate\Routing\Route($method, 'drivers/{driver}', fn () => null);
            $route->bind(Request::create('/drivers/'.$driver->id, $method));
            $request->setRouteResolver(fn () => $route);
            $rules = array_intersect_key($request->rules(), ['email' => true, 'password' => true]);
            $this->assertTrue(validator(['email' => $driver->email, 'password' => null], $rules)->passes());
            $this->assertTrue(validator(['email' => auth()->user()->email], $rules)->fails());
        }
    }
}
