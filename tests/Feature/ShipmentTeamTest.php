<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Cargo\Entities\Branch;
use Modules\Cargo\Entities\Driver;
use Modules\Cargo\Entities\Staff;
use Modules\Users\Services\MobileAccess;
use Tests\TestCase;

class ShipmentTeamTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $reviewer;
    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->loginUser(1);
        $this->reviewer = $this->loginUser(1);
        $this->branch = Branch::create(['name'=>'Central','email'=>'branch@example.test','code'=>123,'user_id'=>$this->admin->id]);
        $this->actingAs($this->admin);
    }

    private function loginUser(int $role): User
    {
        return User::create(['name'=>'Test user','email'=>uniqid().'@example.test','password'=>bcrypt('test-password'),'role'=>$role,'verified'=>true]);
    }

    private function input(User $user): array
    {
        return ['action'=>'submit','email'=>$user->email,'user_id'=>$user->id,'branch_id'=>$this->branch->id,
            'confirm_link'=>1,'reason'=>'Verified identity','partner_organization'=>'Courier Ltd','country_code'=>'260',
            'responsible_mobile'=>'977123456','responsible_name'=>'Owner','national_id'=>'test-only'];
    }

    private function decision(): array
    {
        return ['action'=>'approve','request_id'=>DB::table('shipment_team_requests')->max('id'),
            'revision'=>1,'current_password'=>'test-password','reason'=>'Reviewed documents'];
    }

    public function test_admin_membership_requires_independent_confirmation_and_preserves_identity(): void
    {
        $password = $this->admin->password;
        foreach (['link-driver'=>'driver','partners'=>'agent'] as $team=>$app) {
            $url = route('shipment.team', $team);
            $this->actingAs($this->admin)->post($url, ['action'=>'lookup','email'=>$this->admin->email])
                ->assertOk()->assertSee('an admin user');
            $input = $this->input($this->admin);
            $this->postJson($url, ['confirm_link'=>0]+$input)->assertStatus(422);
            $this->post($url, $input)->assertRedirect();
            $this->postJson($url, $input)->assertStatus(422);
            $this->assertNull(app(MobileAccess::class)->version($this->admin, $app));
            $this->postJson($url, $this->decision())->assertForbidden();
            $this->actingAs($this->reviewer)->get($url)->assertOk()->assertSee('Approve');
            $this->postJson($url, ['current_password'=>'wrong']+$this->decision())->assertStatus(422);
            $this->post($url, $this->decision())->assertRedirect();
            $this->postJson($url, $this->decision())->assertStatus(409);
            $this->get($url)->assertOk()->assertSee('Approved');
            $version = app(MobileAccess::class)->version($this->admin, $app);
            $this->assertNotNull($version);
            $prefix = '/api/v1/mobile/'.$app.'/auth/';
            $this->mock(\Modules\CustomerPortalApi\Services\Portal\PortalPasswordChallenge::class,
                fn ($challenge) => $challenge->shouldNotReceive('send','consume'));
            $this->postJson($prefix.'password/forgot',['identifier'=>$this->admin->email])->assertOk();
            $this->postJson($prefix.'password/reset',['identifier'=>$this->admin->email,'code'=>'123456',
                'password'=>'test-change','password_confirmation'=>'test-change'])->assertStatus(422);
            $token = $this->postJson($prefix.'login',['identifier'=>$this->admin->email,'password'=>'test-password'])
                ->assertOk()->json('data.access_token');
            $this->withToken($token)->getJson($prefix.'me')->assertOk();
            $this->post($url, ['action'=>'suspend','identity_email'=>$this->admin->email,'version'=>$version,
                'current_password'=>'test-password']+$input)->assertRedirect();
            $this->withToken($token)->getJson($prefix.'me')->assertUnauthorized();
            $this->get($url)->assertOk()->assertSee('Suspended');
            $this->assertSame($password, $this->admin->refresh()->password);
            $this->assertEquals(1, $this->admin->role);
        }
        $this->assertDatabaseHas('drivers',['user_id'=>$this->admin->id,'is_archived'=>1]);
        $this->assertDatabaseCount('users', 2);
    }

    public function test_staff_without_permissions_or_impersonating_cannot_mutate(): void
    {
        $url = route('shipment.team','partners');
        $staff = $this->loginUser(0);
        Staff::create(['user_id'=>$staff->id,'branch_id'=>$this->branch->id,'code'=>701,'responsible_mobile'=>'123456789']);
        $input = $this->input($this->loginUser(4));
        $this->actingAs($staff)->postJson($url,$input)->assertForbidden();
        $this->postJson(route('drivers.store'),[])->assertForbidden();
        $staff->givePermissionTo(['manage-partners','view-partners']);
        $this->get($url)->assertOk()->assertDontSee('Add Partner Agent');
        $this->get($url.'?add=1')->assertForbidden();
        $this->postJson($url,$input)->assertForbidden();
        $staff->givePermissionTo('create-partners');
        $this->get($url.'?add=1')->assertOk()->assertSee('Add Partner Agent')->assertSee('Check account')
            ->assertDontSee('Pending approval (');
        $this->postJson($url,['branch_id'=>98765]+$input)->assertForbidden();
        $this->postJson($url,$this->input($this->admin))->assertForbidden();
        $this->post($url,$input)->assertRedirect();
        $this->postJson($url,$this->decision())->assertForbidden();
        $this->actingAs($this->admin)->withSession(['impersonator_id'=>77])->postJson($url,$this->decision())->assertForbidden();
        $this->assertDatabaseCount('mobile_access_events',0);
    }

    public function test_new_accounts_are_created_only_after_review_and_stale_edits_fail(): void
    {
        $url = route('shipment.team','partners');
        $input = ['email'=>'new@example.test','user_id'=>0,'password'=>'new-password','password_confirmation'=>'new-password','name'=>'New Partner']+$this->input($this->admin);
        $this->post($url,$input)->assertRedirect();
        $this->assertDatabaseMissing('users',['email'=>$input['email']]);
        $this->post($url,['action'=>'edit']+$this->decision()+$input)->assertRedirect();
        $this->actingAs($this->reviewer)->postJson($url,$this->decision())->assertStatus(409);
        $this->post($url,['revision'=>2]+$this->decision())->assertRedirect();
        $this->assertDatabaseHas('users',['email'=>$input['email'],'role'=>6]);
    }

    public function test_driver_lookup_is_separate_from_the_approval_roster(): void
    {
        $url = route('shipment.team','link-driver');
        $this->actingAs($this->admin)->get($url)->assertOk()->assertSee('team_members')
            ->assertSee($url.'?add=1')->assertDontSee('Check account');
        $this->get($url.'?add=1')->assertOk()->assertSee('Check account')->assertDontSee('team_members');
        $this->post($url,['action'=>'lookup','email'=>$this->admin->email])
            ->assertOk()->assertSee('an admin user')->assertDontSee('team_members');
        $this->assertDatabaseCount('shipment_team_requests',0);
    }

    public function test_duplicate_on_original_create_form_opens_confirmation_without_writing(): void
    {
        $url = route('shipment.team','link-driver');
        $this->post(route('drivers.store'), ['email'=>$this->admin->email])->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee('an admin user');
        $this->assertDatabaseCount('shipment_team_requests',0);
        $this->assertDatabaseCount('drivers',0);
    }

    public function test_original_create_form_waits_for_approval_and_driver_can_be_restored(): void
    {
        $url = route('shipment.team','link-driver');
        $input = ['email'=>'new@example.test','user_id'=>0,'password'=>'new-password','password_confirmation'=>'new-password','name'=>'New Driver']+$this->input($this->admin);
        $this->post(route('drivers.store'),$input)->assertSessionHasNoErrors()->assertRedirect($url);
        $this->assertDatabaseCount('drivers',0);
        $this->actingAs($this->reviewer)->post($url,$this->decision())->assertSessionHasNoErrors()->assertRedirect();
        $user = User::whereEmail($input['email'])->firstOrFail();
        $driver = Driver::where('user_id',$user->id)->firstOrFail();
        $version = app(MobileAccess::class)->version($user,'driver');
        $this->post($url,['action'=>'deactivate','identity_email'=>$user->email,'version'=>$version]+$this->input($user))->assertRedirect();
        $this->assertTrue((bool) $driver->refresh()->is_archived);
        $this->assertTrue(\Modules\Users\Services\ShipmentTeam::suspendedDriver($user));
        $this->actingAs($user)->get(route('drivers.show',$driver->id))->assertForbidden();
        $this->actingAs($this->admin)->post($url,$this->input($user))->assertRedirect();
        $this->actingAs($this->reviewer)->post($url,$this->decision())->assertSessionHasNoErrors()->assertRedirect();
        $this->assertFalse((bool) $driver->refresh()->is_archived);
        $this->assertFalse(\Modules\Users\Services\ShipmentTeam::suspendedDriver($user));
        $this->assertDatabaseCount('drivers',1);
        $this->assertNotEquals($version,app(MobileAccess::class)->version($user,'driver'));
    }

    public function test_rejection_cancel_and_promotion_do_not_grant_access(): void
    {
        $user = $this->loginUser(4);
        $url = route('shipment.team','partners');
        foreach (['reject','cancel','approve'] as $action) {
            $this->actingAs($this->admin)->post($url,$this->input($user))->assertRedirect();
            $this->actingAs($this->reviewer)->post($url,['action'=>$action]+$this->decision())->assertRedirect();
            $this->assertSame($action === 'approve', app(MobileAccess::class)->version($user,'agent') !== null);
        }
        $user->update(['role'=>1]);
        $this->assertNull(app(MobileAccess::class)->version($user,'agent'));
    }

    public function test_partner_edit_keeps_old_membership_until_separate_approval(): void
    {
        $url = route('shipment.team','partners');
        $user = $this->loginUser(4);
        $input = $this->input($user);
        $this->post($url,$input)->assertRedirect();
        $this->actingAs($this->reviewer)->post($url,$this->decision())->assertRedirect();
        $access = app(MobileAccess::class);
        $old = $access->version($user,'agent');
        $this->actingAs($this->admin)->post($url,['action'=>'amend','version'=>$old,'partner_organization'=>'New organization']+$input)
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($old,$access->version($user,'agent'));
        $this->actingAs($this->reviewer)->post($url,$this->decision())->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNotEquals($old,$access->version($user,'agent'));
        $this->assertSame('New organization',$access->latest($user->id,'agent')->partner_organization);
    }

    public function test_pending_grant_cannot_be_bypassed_and_production_is_closed(): void
    {
        $url = route('shipment.team','partners');
        $user = $this->loginUser(4);
        $input = $this->input($user);
        $this->post($url,$input)->assertRedirect();
        $this->actingAs($this->reviewer)->postJson(route('users.mobile-access.store',[$user->id,'agent']),
            ['action'=>'grant','version'=>0]+$input)->assertStatus(422);
        app()->detectEnvironment(fn () => 'production');
        $this->getJson($url)->assertForbidden();
        $this->withSession(['_token' => 'csrf-test'])->withHeader('X-CSRF-TOKEN', 'csrf-test');
        $this->postJson($url,$this->decision())->assertForbidden();
        $this->assertDatabaseCount('mobile_access_events',0);
    }

    public function test_staff_agent_requires_active_branch_profile_and_independent_reactivation(): void
    {
        $url = route('shipment.team','partners');
        $staff = $this->loginUser(0);
        $input = ['engagement'=>'internal'] + $this->input($staff);
        $this->postJson($url,$input)->assertUnprocessable();
        $this->postJson($url,['engagement'=>'internal'] + $this->input($this->loginUser(4)))->assertUnprocessable();
        $profile = Staff::create(['user_id'=>$staff->id,'branch_id'=>$this->branch->id,'code'=>751,'responsible_mobile'=>'123456789']);
        $this->post($url,['action'=>'lookup','email'=>$staff->email])->assertOk()->assertSee('Internal staff');
        $other = Branch::create(['name'=>'Other','code'=>1234,'email'=>'other@example.test','user_id'=>$this->reviewer->id]);
        $this->postJson($url,['branch_id'=>$other->id]+$input)->assertUnprocessable();
        $this->post($url,$input)->assertSessionHasNoErrors()->assertRedirect();
        $this->postJson($url,$this->decision())->assertForbidden();
        $this->actingAs($this->reviewer)->get($url)->assertOk()->assertSee('Staff agent');
        $this->postJson($url,['action'=>'edit','branch_id'=>$other->id]+$this->decision())->assertUnprocessable();
        $profile->update(['is_archived'=>1]);
        $this->postJson($url,$this->decision())->assertUnprocessable();
        $profile->update(['is_archived'=>0]);
        $this->post($url,$this->decision())->assertSessionHasNoErrors()->assertRedirect();
        $access = app(MobileAccess::class);
        $grant = $access->latest($staff->id,'agent');
        $this->assertSame('internal',$grant->engagement);
        $this->assertNull($grant->partner_organization);
        $this->assertSame($profile->id,$grant->profile_id);
        $wallet = route('shipment.float',['user'=>$staff->id,'app'=>'agent']);
        $this->get($wallet)->assertOk()->assertSee('Internal staff can work without purchasing float.')
            ->assertDontSee('Minimum balance only');
        $api = '/api/v1/mobile/agent';
        $token = $this->postJson($api.'/auth/login',['identifier'=>$staff->email,'password'=>'test-password'])
            ->assertOk()->json('data.access_token');
        $this->withToken($token)->getJson($api.'/wallet')->assertOk()->assertJsonPath('data.mode','exempt');
        $this->withToken($token)->putJson($api.'/availability',['available'=>true,'revision'=>0])
            ->assertOk()->assertJsonPath('data.available',true);
        $this->assertDatabaseCount('operator_entries',0);
        $this->post($url,['action'=>'suspend','identity_email'=>$staff->email,'version'=>$grant->id]+$input)->assertRedirect();
        $this->assertNull($access->version($staff,'agent'));
        $this->get($url.'?member='.$staff->id)->assertOk()->assertSee('Request reactivation');
        $this->post($url,$input)->assertSessionHasNoErrors()->assertRedirect();
        $this->postJson($url,$this->decision())->assertForbidden();
        $this->actingAs($this->admin)->post($url,$this->decision())->assertSessionHasNoErrors()->assertRedirect();
        $this->assertGreaterThan($grant->id,$access->version($staff,'agent'));
        $this->withToken($token)->getJson($api.'/wallet')->assertUnauthorized();
        $this->assertEquals(0,$staff->refresh()->role);
    }

    public function test_float_policy_requires_independent_review_and_valid_rates(): void
    {
        $user = $this->loginUser(4);
        $input = ['action'=>'grant','version'=>0]+$this->input($user);
        $access = app(MobileAccess::class);
        $access->decide($this->admin,$user->id,'agent',$input);
        $url = route('shipment.float',['user'=>$user->id,'app'=>'agent']);
        $this->get($url)->assertOk()->assertSee('Propose terms');
        $rules = ['engagement'=>'external','mode'=>'balance','minimum'=>150,'fee'=>0,'fee_bps'=>0,
            'commission'=>0,'commission_bps'=>1000,'cutoff'=>'00:00','alert'=>500,'topup_min'=>100,'topup_max'=>100000,
            'action'=>'propose','previous'=>0,'grant'=>$access->version($user,'agent'),'reason'=>'Pilot'];
        $this->postJson($url,['fee'=>50]+$rules)->assertStatus(422);
        $this->post($url,$rules)->assertSessionHasNoErrors()->assertRedirect();
        $approve = ['action'=>'approve','proposal'=>DB::table('operator_terms')->value('id')];
        $this->postJson($url,$approve)->assertForbidden();
        $this->actingAs($user)->postJson($url,$approve)->assertForbidden();
        $this->actingAs($this->reviewer)->get($url)->assertOk()->assertSee('Review proposed changes');
        $this->post($url,$approve)->assertRedirect();
        $this->postJson($url,$approve)->assertStatus(409);
        $this->get($url)->assertOk()->assertSee('FLOAT_REQUIRED');
    }

    public function test_finance_cases_are_scoped_dual_controlled_and_never_execute_cash(): void
    {
        $agent = $this->loginUser(4);
        $access = app(MobileAccess::class);
        $access->decide($this->admin,$agent->id,'agent',['action'=>'grant','version'=>0]+$this->input($agent));
        $grant = $access->version($agent,'agent');
        $url = route('shipment.float',['user'=>$agent->id,'app'=>'agent']);
        $terms = DB::table('operator_terms')->insertGetId(['user_id'=>$agent->id,'role'=>'agent','grant_id'=>$grant,
            'previous'=>0,'rules'=>json_encode(['engagement'=>'external','mode'=>'balance','minimum'=>1,'fee'=>0,
            'fee_bps'=>0,'commission'=>250,'commission_bps'=>0,'alert'=>100,'topup_min'=>100,'topup_max'=>100000]),
            'author'=>$this->admin->id,'reason'=>'Test','status'=>'approved']);
        $entries = [];
        foreach (['purchase'=>900,'commission_pending'=>250,'delivery'=>-200] as $kind=>$amount) {
            $entries[$kind] = DB::table('operator_entries')->insertGetId(['user_id'=>$agent->id,'role'=>'agent','terms_id'=>$terms,
                'kind'=>$kind,'amount_minor'=>$amount,'reference'=>$kind.':fixture','created_at'=>now()]);
        }
        $this->get($url)->assertOk()->assertSee('Operator statement')->assertSee('purchase:fixture');
        $input = ['action'=>'submit_case','reason'=>'Reconcile','grant'=>$grant];
        $this->postJson($url,['kind'=>'payout','entry'=>$entries['purchase']]+$input)->assertUnprocessable();
        $this->postJson($url,['kind'=>'refund','entry'=>9999]+$input)->assertNotFound();
        foreach (['purchase'=>'refund','commission_pending'=>'payout','delivery'=>'reversal'] as $entryKind=>$kind) {
            $entry = $entries[$entryKind];
            $body = compact('kind','entry')+$input;
            $this->actingAs($this->admin)->post($url,$body)->assertRedirect();
            $this->postJson($url,$body)->assertStatus(409);
            $case = DB::table('operator_settlement_cases')->where('open_entry',$entry)->value('id');
            $review = ['action'=>'approve_case','entry'=>$entry,'case'=>$case];
            $this->postJson($url,$review)->assertForbidden();
            $this->actingAs($this->reviewer)->get($url)->assertOk()->assertSee('Approve '.$kind);
            $this->post($url,$review)->assertRedirect();
            $this->postJson($url,$review)->assertStatus(409);
            $this->postJson($url,$body)->assertStatus(409);
        }
        $wallet = new \Modules\Cargo\Services\Mobile\OperatorWallet(\Modules\Cargo\Services\Mobile\Operator::current($agent->id,'agent'));
        $this->assertSame(900,$wallet->summary()['availableMinor']);
        $this->assertSame(250,$wallet->summary()['pendingCommissionMinor']);
        $this->assertSame('approved',$wallet->statement(null,50)->firstWhere('kind','purchase')->settlement->status);
        $report = $this->get($url)->assertOk()->assertSee('Wallet reconciliation')
            ->assertSee('Approved payouts awaiting transfer')->assertSee('Approved refunds awaiting transfer')
            ->viewData('reconciliation');
        $this->assertSame(900, $report['float']);
        $this->assertSame(250, $report['commission']);
        $this->assertSame(200, $report['rows']['fee_reversal']['expected']);
        $this->assertSame(0, $report['rows']['fee_reversal']['mismatched']);
        $this->assertSame(3, $report['issues']); // The original fixture entries have no sources.
        $this->assertDatabaseCount('operator_entries',4);
    }

    public function test_commission_reversal_does_not_credit_float_or_expose_the_statement_to_operators(): void
    {
        $agent = $this->loginUser(4);
        $access = app(MobileAccess::class);
        $access->decide($this->admin, $agent->id, 'agent', ['action'=>'grant','version'=>0] + $this->input($agent));
        $grant = $access->version($agent, 'agent');
        $url = route('shipment.float', ['user'=>$agent->id,'app'=>'agent']);
        $this->actingAs($agent)->get($url)->assertForbidden();
        $this->actingAs($this->admin);
        $rules = ['mode'=>'balance','engagement'=>'external','minimum'=>1,'fee'=>0,'fee_bps'=>0,
            'commission'=>300,'commission_bps'=>0,'alert'=>100,'topup_min'=>100,'topup_max'=>100000];
        $terms = DB::table('operator_terms')->insertGetId(['user_id'=>$agent->id,'role'=>'agent','grant_id'=>$grant,
            'previous'=>0,'rules'=>json_encode($rules),'author'=>$this->admin->id,'reason'=>'Test','status'=>'approved']);
        $entry = DB::table('operator_entries')->insertGetId(['user_id'=>$agent->id,'role'=>'agent','terms_id'=>$terms,
            'kind'=>'commission_pending','amount_minor'=>300,'reference'=>'commission_pending:fixture','created_at'=>now()]);
        $this->post($url, ['action'=>'submit_case','kind'=>'reversal','entry'=>$entry,'grant'=>$grant,
            'reason'=>'Duplicate commission'])->assertRedirect();
        $approval = ['action'=>'approve_case','entry'=>$entry,'case'=>DB::table('operator_settlement_cases')->value('id')];
        $this->postJson($url, $approval)->assertForbidden();
        $this->actingAs($this->reviewer)->post($url, $approval)->assertRedirect();
        $report = $this->get($url)->assertOk()->assertSee('References for review')->viewData('reconciliation');
        $this->assertSame(0, $report['commission']);
        $this->assertSame(0, $report['float']);
        $this->assertFalse($report['balanceWarning']);
        $this->assertSame(-300, $report['rows']['commission_reversal']['expected']);
        $this->assertSame(0, $report['rows']['commission_reversal']['mismatched']);
        $this->assertSame('commission_pending:fixture', $report['examples'][0]->reference);
        $this->assertDatabaseCount('operator_entries', 2);
        DB::table('operator_settlement_cases')->where('entry_id',$entry)->update(['reviewer'=>$this->admin->id]);
        $invalid = $this->get($url)->assertOk()->viewData('reconciliation');
        $this->assertSame(1,$invalid['settlementIssues']);
        $this->assertSame(0,$invalid['rows']['commission_reversal']['expected']);
        $this->assertDatabaseCount('operator_entries', 2);
    }

    public function test_roster_search_filters_and_member_details_are_scoped(): void
    {
        $url = route('shipment.team','partners');
        $staff = $this->loginUser(0);
        Staff::create(['user_id'=>$staff->id,'branch_id'=>$this->branch->id,'code'=>701,'responsible_mobile'=>'123456789']);
        $staff->givePermissionTo(['manage-partners','view-partners']);
        $other = Branch::create(['name'=>'Remote','email'=>'remote@example.test','code'=>124,'user_id'=>$this->reviewer->id]);
        $local = $this->loginUser(4);
        $foreign = $this->loginUser(4);
        foreach ([$local,$foreign] as $user) {
            app(MobileAccess::class)->decide($this->admin,$user->id,'agent',[
                'action'=>'grant','version'=>0,'branch_id'=>$user === $local ? $this->branch->id : $other->id,
                'partner_organization'=>'Courier <test>',
            ]+$this->input($user));
        }
        $this->actingAs($staff);
        $draw = $url.'?draw=1&start=0&length=10&order[0][column]=1&order[0][dir]=asc';
        $this->getJson($draw.'&search[value]='.urlencode($local->email))->assertOk()->assertJsonPath('recordsTotal',1)
            ->assertJsonPath('recordsFiltered',1)->assertJsonPath('data.0.id',$local->id)
            ->assertJsonPath('data.0.membership','Courier &lt;test&gt;')->assertDontSee('Float &amp; earnings',false);
        $this->getJson($draw.'&branch='.$other->id)->assertJsonPath('recordsFiltered',0);
        $this->getJson($draw.'&status=suspended')->assertJsonPath('recordsFiltered',0);
        $this->get($url.'?member='.$foreign->id)->assertNotFound();
        $this->get($url.'?member='.$local->id)->assertOk()->assertSee($local->email)->assertDontSee('Edit partnership');
        $this->actingAs($this->admin)->getJson($draw)->assertJsonPath('recordsTotal',2);
        $this->get($url.'?member='.$local->id)->assertOk()->assertSee('Edit partnership');
    }
}
