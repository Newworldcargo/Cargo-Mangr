<?php

namespace Tests\Feature;

use App\Models\User;
use Firebase\JWT\{JWT, Key};
use Illuminate\Support\Facades\Http;
use Modules\Cargo\Services\Mobile\Realtime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Cargo\Entities\{Branch, Client, Country, Driver, OnlineBookingRequest, Shipment, State};
use Modules\Cargo\Events\ShipmentAction;
use Modules\Cargo\Services\Mobile\Dispatch;
use Modules\Cargo\Services\ShipmentDispatchService;
use Modules\Users\Services\MobileAccess;
use Tests\TestCase;

class MobileOperationsTest extends TestCase
{
    use RefreshDatabase;

    private array $tokens;
    private User $agent, $driver, $admin, $customer;
    private Shipment $shipment;
    private int $id;
    private string $csrf;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->detectEnvironment(fn () => 'staging');
        foreach (['admin', 'customer', 'driver', 'agent'] as $name) {
            $this->$name = User::create(['role' => $name === 'admin' ? 1 : 4, 'verified' => true,
                'name' => ucfirst($name), 'email' => $name.'@example.test', 'password' => bcrypt('fixture')]);
        }
        config(['app.debug' => false, 'app.url' => 'https://staging.newworldcargo.com',
            'mail.driver' => 'log', 'cache.stores.isolated' => ['driver' => 'array'],
            'cache.default' => 'isolated', 'mobile_staging.otp_users' => [$this->customer->id => $this->customer->email]]);
        $client = Client::create(['name' => 'Customer', 'email' => $this->customer->email, 'user_id' => $this->customer->id,
            'code' => 871, 'responsible_mobile' => '+260970000001', 'is_archived' => 0]);
        $branch = Branch::create(['name' => 'Depot', 'email' => 'depot@example.test', 'code' => 881,
            'user_id' => $this->admin->id]);
        $input = ['branch_id' => $branch->id, 'action' => 'grant', 'version' => 0,
            'reason' => 'Test approval', 'confirm_link' => 1];
        $access = app(MobileAccess::class);
        $access->decide($this->admin, $this->agent->id, 'agent', $input + ['partner_organization' => 'Partner']);
        $access->decide($this->admin, $this->driver->id, 'driver', $input + ['responsible_mobile' => '970000000',
            'country_code' => '260', 'responsible_name' => 'Driver', 'national_id' => 'test-only']);
        // Exercise compatibility for memberships already provisioned before float rollout.
        DB::table('mobile_access_events')->whereIn('user_id',[$this->agent->id,$this->driver->id])->update(['engagement'=>null]);
        $this->shipment = Shipment::create(['code' => 'BOX-1', 'status_id' => Shipment::APPROVED_STATUS,
            'branch_id' => $branch->id, 'client_id' => $client->id, 'type' => Shipment::DROPOFF,
            'shipping_date' => now()->toDateString(), 'client_address' => 'Origin', 'reciver_address' => 'Destination']);
        app(ShipmentDispatchService::class)->send($this->admin, $this->shipment->id, Driver::sole()->id);
        $this->id = $this->offer();
        $this->withHeader('X-NWC-Mobile-Client', '1');
        foreach (['agent', 'driver', 'customer'] as $role) {
            $base = $role === 'customer' ? '/api/v1' : "/api/v1/mobile/$role";
            $login = $this->postJson($base.'/auth/login', ['identifier' => $this->$role->email, 'password' => 'fixture'])->assertOk();
            $this->tokens[$role] = $login->json($role === 'customer' ? 'meta.mobileSession.token' : 'data.access_token');
        }
        $this->csrf = $login->json('meta.mobileSession.csrfToken');
    }

    public function test_go_quote_prices_server_distance_with_attribution_and_rejects_disconnected_routes(): void
    {
        $this->withToken($this->tokens['customer'])->withHeader('X-CSRF-Token', $this->csrf);
        \Modules\Cargo\Entities\ShipmentSetting::create(['key'=>'mobile_pricing_currency','value'=>'ZMW']);
        \Modules\Cargo\Entities\ShipmentSetting::create(['key'=>'mobile_pricing_local_advance_enabled','value'=>'1']);
        $dir = sys_get_temp_dir().'/route-'.bin2hex(random_bytes(6));
        mkdir($dir,0700);
        file_put_contents($dir.'/nwc_stage.json', json_encode(['tenant'=>'nwc_stage',
            'planner'=>str_repeat('a',64),'fleet'=>str_repeat('b',64),
            'roster'=>str_repeat('c',64),'travel'=>str_repeat('d',64)]));
        config(['nwc_routes.provider'=>'go','nwc_matching.enabled'=>true,'nwc_matching.credentials'=>$dir,
            'customerportalapi.booking_pricing.services.local.base_fee'=>55,
            'customerportalapi.booking_pricing.services.local.per_km'=>6,
            'customerportalapi.booking_pricing.services.local.per_kg'=>2]);
        $items = [['name'=>'Box','quantity'=>2,'weight'=>2]];
        $request = ['service'=>'local','bookingType'=>'local_delivery','distanceKm'=>0.1,
            'pickup'=>['latitude'=>-15.3665,'longitude'=>28.3206],
            'destination'=>['latitude'=>-15.4162,'longitude'=>28.3074],
            'cargo'=>['items'=>$items,'totalWeight'=>4,'fragile'=>false]];
        Http::fakeSequence()->push(['distance_m'=>8250.0,'seconds'=>1200.4,'geometry'=>[['lat'=>0,'lon'=>0]]])
            ->push(['code'=>'NO_ROAD_PATH'],422);
        try {
            $quote = $this->postJson('/api/v1/bookings/quote',$request)->assertCreated()->assertJsonPath('data.total',112.5)
                ->assertJsonPath('data.currency','ZMW')->assertJsonPath('data.quotePayload.currency','ZMW')
                ->assertJsonPath('data.formattedTotal','K 112.50')
                ->assertJsonPath('data.distanceKm',8.25)->assertJsonPath('data.distanceSource','osm_road')
                ->assertJsonPath('data.estimatedDurationMinutes',21)->json('data');
            $this->assertStringContainsString('OpenStreetMap', $quote['distanceAttribution']);
            $this->assertArrayNotHasKey('geometry', $quote);
            $this->postJson('/api/v1/bookings/quote',$request)->assertStatus(503)->assertJsonPath('error.code','ROUTE_UNAVAILABLE');
            Http::assertSentCount(2);
        } finally {
            unlink($dir.'/nwc_stage.json');
            rmdir($dir);
        }
    }

    private function offer(): int
    {
        return app(Dispatch::class)->offer($this->shipment->id, $this->agent->id, $this->driver->id, 1, 30);
    }

    private function send(string $role, string $method, string $path, array $body = [])
    {
        return $this->withToken($this->tokens[$role])->json($method, "/api/v1/mobile/$role/$path", $body);
    }

    private function action(string $role, string $action, int $revision, string $reference = 'BOX-1')
    {
        return $this->send($role, 'POST', "assignments/{$this->id}/actions", compact('action', 'revision', 'reference'));
    }

    private function ready(string $role): void
    {
        $this->send($role, 'PUT', 'availability', ['available' => true, 'revision' => 0])->assertOk()
            ->assertJsonPath('data.revision', 1)->assertJsonPath('data.available', true);
    }

    public function test_mobile_saved_methods_and_operator_contracts(): void
    {
        $fixtures = [];
        $this->ready('agent');
        foreach (['agent', 'driver'] as $role) {
            if ($role === 'driver') {
                $this->action('agent', 'accept', 1)->assertOk();
            }
            $terms = $this->terms($role, []);
            foreach (range(100, 150) as $amount) {
                $this->fund($terms, $amount);
            }
            $fixtures[$role]['id'] = $this->$role->id;
            foreach (['dashboard', 'wallet', 'assignments?page=1'] as $path) {
                $fixtures[$role][$path] = $this->send($role, 'GET', $path)->assertOk()->json('data');
            }
            $this->assertCount(1, $fixtures[$role]['assignments?page=1']['items']);
            $this->assertSame(1, $fixtures[$role]['dashboard']['offers']);
            $wallet = $fixtures[$role]['wallet'];
            $this->assertArrayHasKey('pendingPurchase', $wallet);
            $this->assertIsInt($wallet['nextBefore']);
            $next = 'wallet?limit=50&before='.$wallet['nextBefore'];
            $fixtures[$role][$next] = $this->send($role, 'GET', $next)->assertOk()
                ->assertJsonCount(1, 'data.entries')->assertJsonPath('data.nextBefore', null)->json('data');
        }
        $fixtures['dashboard'] = $this->send('customer', 'GET', 'dashboard')->assertOk()->json('data');
        $url = '/api/v1/payment-methods';
        $table = 'customer_portal_payment_methods';
        $details = ['phone' => '+260977123456', 'provider' => 'Airtel'];
        $input = ['method' => 'mobile', 'label' => 'Mobile money', 'detail' => 'Airtel · '.$details['phone']] + $details;
        $fixtures['input'] = $input;
        $this->withHeader('X-CSRF-Token', 'invalid')->postJson($url, $input)->assertStatus(419);
        $this->withHeader('X-CSRF-Token', $this->csrf);
        foreach (['phone' => 'invalid', 'provider' => 'invalid', 'method' => 'card'] as $key => $value) {
            $this->postJson($url, [$key => $value] + $input)->assertStatus(422);
        }
        $saved = $this->postJson($url, $input)->assertCreated()->assertJsonPath('data.isDefault', true)
            ->assertJsonFragment($details)->json('data');
        $fixtures['saved'] = $saved;
        $id = $saved['id'];
        $this->assertIsString($id);
        $row = DB::table($table)->find($id);
        $this->assertStringNotContainsString($details['phone'], json_encode($row));
        $this->assertNotEmpty($row->mobile_details);
        $foreign = DB::table($table)->insertGetId(['client_id' => 99999, 'method' => 'mobile',
            'label' => 'Other', 'detail' => 'Other']);
        $this->deleteJson("$url/$foreign")->assertNotFound();
        $this->patchJson("$url/$foreign/default")->assertNotFound();
        $list = $this->getJson($url)->assertOk()->assertJsonCount(1, 'data')->assertJsonFragment($details);
        $this->assertTrue($list->headers->hasCacheControlDirective('no-store'));
        $fixtures['list'] = $list->json('data');
        $this->postJson($url, ['isDefault' => true] + $input)->assertCreated();
        $fixtures['default'] = $this->patchJson("$url/$id/default")->assertOk()
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.isDefault', true)
            ->assertJsonPath('data.1.isDefault', false)->json('data');
        $this->patchJson("$url/$id/default")->assertJsonPath('data.0.isDefault', true);
        $this->deleteJson("$url/$id")->assertNoContent();
        $this->assertNull(DB::table($table)->find($id)->mobile_details);
        $this->patchJson("$url/$id/default")->assertNotFound();
        $this->getJson($url)->assertJsonCount(1, 'data');

        DB::table($table)->insert(['client_id' => $row->client_id, 'method' => 'mobile',
            'label' => 'Mobile money', 'detail' => 'Masked legacy record']);
        $fixtures['legacy'] = collect($this->getJson($url)->assertOk()->json('data'))
            ->firstWhere('detail', 'Masked legacy record');
        $this->assertArrayNotHasKey('phone', $fixtures['legacy']);
        if ($path = getenv('NWC_MOBILE_FIXTURES')) {
            file_put_contents($path, json_encode($fixtures, JSON_THROW_ON_ERROR));
        }
    }

    private function configureLiveCollections(): void
    {
        config(['customerportalapi.payment_provider' => 'lipila', 'lipila.base_url' => 'https://api.lipila.dev',
            'lipila.callback_url' => 'https://staging.newworldcargo.com/api/v1/payments/lipila/webhook',
            'lipila.secret_key' => '', 'lipila.webhook_secret' => '', 'lipila.enabled' => false,
            'lipila.staging_live' => ['enabled' => true, 'secret_key' => 'fixture',
                'webhook_secret' => base64_encode(random_bytes(32))]]);
    }

    public function test_live_collection_replay_and_reconciliation_isolation(): void
    {
        $this->configureLiveCollections();
        $this->terms('agent', []);
        $this->terms('driver', []);
        Http::fake(fn ($request) => $request->method() === 'POST' ? Http::response([], 504)
            : Http::response(['referenceId' => $request['referenceId'], 'type' => 'Collection',
                'currency' => 'ZMW', 'amount' => 5, 'status' => 'Successful']));
        $this->assertFalse(app(\Modules\CustomerPortalApi\Services\LipilaGateway::class)->configured());
        $gateway = \Modules\CustomerPortalApi\Services\StagingCollection::class;
        $this->assertNull($gateway::forReference((string) \Illuminate\Support\Str::uuid(), 'agent'));
        $this->app->detectEnvironment(fn () => 'production');
        $this->assertFalse($gateway::active());
        $this->app->detectEnvironment(fn () => 'staging');
        $this->send('agent', 'GET', 'wallet')->assertJsonPath('data.purchasesEnabled', true);
        $this->send('driver', 'GET', 'wallet')->assertJsonPath('data.purchasesEnabled', true);
        $input = ['phone' => '0977000000', 'amountMinor' => 500, 'requestId' => (string) \Illuminate\Support\Str::uuid()];
        config(['lipila.staging_live.enabled' => false]);
        $this->send('driver', 'POST', 'wallet/purchases', $input)->assertStatus(503);
        config(['lipila.staging_live.enabled' => true]);
        $this->send('agent', 'POST', 'wallet/purchases', ['phone' => 'bad'] + $input)->assertUnprocessable();
        $this->assertDatabaseCount('staging_live_collections', 0);
        Http::assertNothingSent();
        $id = $this->send('agent', 'POST', 'wallet/purchases', $input)->assertOk()->json('data.id');
        $this->send('agent', 'POST', 'wallet/purchases', $input)->assertJsonPath('data.id', $id);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === 'https://blz.lipila.io/api/v1/collections/mobile-money'
            && $request->hasHeader('x-api-key', 'fixture') && $request->hasHeader('callbackUrl', config('lipila.callback_url')));
        $payload = ['referenceId' => $id];
        $time = (string) time();
        $signature = hash_hmac('sha256', 'wallet.'.$time.'.'.json_encode($payload),
            base64_decode(config('lipila.staging_live.webhook_secret')), true);
        $headers = ['webhook-id' => 'wallet', 'webhook-timestamp' => $time,
            'webhook-signature' => 'v1,'.base64_encode($signature)];
        $url = '/api/v1/payments/lipila/webhook';
        $this->postJson($url, $payload)->assertUnauthorized();
        $this->assertDatabaseCount('operator_entries', 0);
        $this->postJson($url, $payload, $headers)->assertOk();
        $this->assertDatabaseCount('operator_entries', 1);
        $this->postJson($url, $payload, $headers)->assertOk();
        $this->assertDatabaseCount('payment_webhook_events', 1);
        $this->send('agent', 'POST', "wallet/purchases/$id/verify")->assertJsonPath('data.status', 'credited');
        $this->send('agent', 'GET', 'wallet')->assertJsonPath('data.purchasesEnabled', true);
        $this->send('driver', 'POST', "wallet/purchases/$id/verify")->assertNotFound();
        Http::assertSentCount(2);
        $input['requestId'] = (string) \Illuminate\Support\Str::uuid();
        $this->send('driver', 'POST', 'wallet/purchases', ['amountMinor' => 2000, 'phone' => '0977000001'] + $input)->assertOk();
        Http::assertSentCount(3);
        $this->assertDatabaseCount('staging_live_collections', 2);
        $this->assertDatabaseCount('operator_entries', 1);
    }

    public function test_live_collection_fallback_retries_status_only_and_quarantines_mismatch(): void
    {
        $this->configureLiveCollections();
        $this->terms('driver', []);
        $this->terms('agent', []);
        $status = 'Pending';
        Http::fake(function ($request) use (&$status) {
            if ($request->method() === 'POST') return Http::response([], 504);
            return Http::response(['referenceId' => $request['referenceId'], 'type' => 'Collection',
                'currency' => 'ZMW', 'amount' => 5, 'status' => $status]);
        });
        foreach (['driver' => 500, 'agent' => 600] as $role => $minor) {
            $this->send($role, 'POST', 'wallet/purchases', ['phone' => '0977000000',
                'amountMinor' => $minor, 'requestId' => (string) \Illuminate\Support\Str::uuid()])->assertOk();
        }
        config(['lipila.staging_live.enabled' => false]);
        $this->artisan('payments:reconcile-mobile')->assertExitCode(0);
        Http::assertSentCount(2);
        $this->travel(61)->seconds();
        $this->artisan('payments:reconcile-mobile')->assertExitCode(0);
        $this->artisan('payments:reconcile-mobile')->assertExitCode(0);
        Http::assertSentCount(4);
        $this->assertDatabaseCount('operator_entries', 0);
        $status = 'Successful';
        $this->travel(61)->seconds();
        $this->artisan('payments:reconcile-mobile')->assertExitCode(0);
        $this->assertDatabaseCount('operator_entries', 1);
        $this->assertDatabaseHas('operator_entries', ['role' => 'driver', 'amount_minor' => 500]);
        $this->assertDatabaseHas('operator_purchases', ['role' => 'agent', 'status' => 'review']);
        $this->assertSame(0, DB::table('staging_live_collections')->whereNotNull('next_check_at')->count());
        $this->artisan('payments:reconcile-mobile --report')
            ->expectsOutput('agent review 1')->expectsOutput('driver credited 1')->assertExitCode(0);
        $this->travel(1)->day();
        $this->artisan('payments:reconcile-mobile')->assertExitCode(0);
        Http::assertSentCount(6);
        $this->assertCount(2, Http::recorded(fn ($request) => $request->method() === 'POST'));
    }

    public function test_matching_consent_is_device_scoped_revocable_and_rechecked_after_engine_call(): void
    {
        $role = 'agent';
        $this->ready($role);
        $grant = app(MobileAccess::class)->version($this->agent,$role);
        $branch = $this->shipment->branch_id;
        config(['nwc_matching.enabled'=>true,'nwc_matching.automatic'=>true,'nwc_matching.mobile_checkins'=>false,
            'nwc_matching.hubs'=>[$branch=>['lat'=>-15.387,'lon'=>28.31]],
            'nwc_matching.fleet'=>[$grant=>['capacity_g'=>5000,'vehicle'=>'agent']]]);
        $start = ['revision'=>1,'consent'=>true,'foreground'=>true];
        $this->send($role,'GET','matching/capability')->assertJsonPath('data.enabled',false);
        $this->send($role,'POST','matching/consent/start',$start)->assertForbidden();
        config(['nwc_matching.mobile_checkins'=>true]);
        $this->send($role,'GET','matching/capability')->assertJsonPath('data.enabled',true);
        $this->send($role,'POST','matching/consent/start',['consent'=>false]+$start)->assertUnprocessable();
        $this->send($role,'POST','matching/consent/start',['revision'=>2]+$start)->assertStatus(409);
        $first = $this->send($role,'POST','matching/consent/start',$start)->assertOk()->json('data.consentId');
        $cacheKey = 'courier:'.hash_hmac('sha256','grant:'.$grant,config('app.key'));
        $this->assertNull(\Illuminate\Support\Facades\Cache::get($cacheKey));
        $this->send('customer','GET','matching/capability')->assertNotFound();
        $this->assertArrayNotHasKey('matching',$this->send('customer','GET','dashboard')->assertOk()->json('data'));
        $original = $this->tokens[$role];
        $this->tokens[$role] = \Modules\CustomerPortalApi\Services\Portal\StagingDeviceGrant::issueOperational($role,$this->agent,$grant)['access_token'];
        try {
            $this->send($role,'POST','matching/consent/start',$start)->assertStatus(409);
            $this->send($role,'POST','matching/consent/end',['consentId'=>$first])->assertStatus(409);
        } finally {
            $this->tokens[$role] = $original;
        }
        $second = $this->send($role,'POST','matching/consent/start',$start)->assertOk()->json('data.consentId');
        $this->assertNotSame($first,$second);
        $this->send($role,'POST','matching/consent/end',['consentId'=>$first])->assertOk();
        $frame = ['revision'=>1,'consent'=>true,'foreground'=>true,'latitude'=>-15.38,'longitude'=>28.31,
            'accuracyMeters'=>8,'capturedAt'=>time(),'consentId'=>$second];
        $this->send($role,'POST','matching/check-in',['consentId'=>$first]+$frame)->assertStatus(409);
        $this->send($role,'POST','matching/consent/end',['consentId'=>$second])->assertOk();
        $this->send($role,'POST','matching/consent/end',['consentId'=>$second])->assertOk();
        $this->send($role,'POST','matching/check-in',$frame)->assertStatus(409);
        $third = $this->send($role,'POST','matching/consent/start',$start)->assertOk()->json('data.consentId');
        $frame['consentId'] = $third;
        $frame['capturedAt'] = time();

        $dir = sys_get_temp_dir().'/match-consent-'.bin2hex(random_bytes(6));
        mkdir($dir,0700);
        config(['nwc_matching.credentials'=>$dir]);
        file_put_contents($dir.'/nwc_rehearsal.json',json_encode(['tenant'=>'nwc_rehearsal',
            'planner'=>str_repeat('a',64),'fleet'=>str_repeat('b',64),'roster'=>str_repeat('c',64)]));
        $class = \Modules\Cargo\Services\Mobile\CollectionPlanner::class;
        $this->app->instance($class,new $class(true));
        $factory = Http::getFacadeRoot();
        Http::swap(new \Illuminate\Http\Client\Factory);
        try {
            // Simulate that withdrawal wins while the network request is in flight.
            Http::fake(function ($request) use ($grant) {
                $this->assertSame('http://127.0.0.1:9087/v1/resources/bulk',$request->url());
                \Illuminate\Support\Facades\Cache::forget('matching-consent:'.hash_hmac('sha256','grant:'.$grant,config('app.key')));
                return Http::response(['accepted'=>1]);
            });
            $this->send($role,'POST','matching/check-in',$frame)->assertStatus(409);
            $this->assertNull(\Illuminate\Support\Facades\Cache::get($cacheKey));
            $this->send($role,'POST','matching/check-in',$frame)->assertStatus(409);
            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::fake(fn()=>Http::response(['accepted'=>1]));
            $this->withHeader('X-CSRF-Token', $this->csrf);
            $near = fn()=> $this->send('customer','POST','nearby-areas',['latitude'=>-15.38,'longitude'=>28.31])->assertOk()->json('data.areas');
            $fix = ['latitude'=>-15.38123,'longitude'=>28.31123,'capturedAt'=>time()] + $frame;
            $private = $this->send($role,'POST','matching/consent/start',$start)->assertOk()->json('data.consentId');
            $this->send($role,'POST','matching/check-in',['consentId'=>$private]+$fix)->assertOk();
            DB::table('mobile_assignments')->where('id',$this->id)->update(['active_shipment'=>null]);
            $this->assertSame([], $near());
            $map = $this->send($role,'POST','matching/consent/start',['showArea'=>true]+$start)->assertOk()
                ->assertJsonPath('data.matchingAccuracyMeters',500)->json('data.consentId');
            $this->send($role,'POST','matching/check-in',['consentId'=>$map,'accuracyMeters'=>500,'capturedAt'=>time()]+$fix)->assertOk();
            DB::table('mobile_assignments')->where('id',$this->id)->update(['active_shipment'=>$this->shipment->id]);
            $this->assertSame([], $near());
            DB::table('mobile_assignments')->where('id',$this->id)->update(['active_shipment'=>null]);
            $cells = $near();
            $this->assertCount(1,$cells);
            $this->assertSame(['latitude'=>-15.38,'longitude'=>28.31,'expiresAt'=>$cells[0]['expiresAt']],$cells[0]);
            $this->assertLessThanOrEqual(time()+20,$cells[0]['expiresAt']);
            config(["nwc_matching.fleet.$grant.map_class"=>'private-fleet-tag']);
            $this->assertArrayNotHasKey('vehicleClass',$near()[0]);
            config(["nwc_matching.fleet.$grant.map_class"=>'small_van']);
            $this->assertSame('small_van',$near()[0]['vehicleClass']);
            $this->send('customer','POST','nearby-areas',['latitude'=>-15.5,'longitude'=>28.31])->assertJsonPath('data.areas',[]);
            $this->send($role,'POST','matching/consent/end',['consentId'=>$map])->assertOk();
            $this->assertSame([], $near());
            $fourth = $this->send($role,'POST','matching/consent/start',$start)->assertOk()->json('data.consentId');
            $this->send($role,'PUT','availability',['available'=>false,'revision'=>1])->assertOk();
            $this->send($role,'POST','matching/check-in',['consentId'=>$fourth,'capturedAt'=>time()]+$frame)->assertStatus(409);
            $this->send($role,'POST','matching/consent/end',['consentId'=>$fourth])->assertOk();
        } finally {
            Http::swap($factory);
            unlink($dir.'/nwc_rehearsal.json');
            rmdir($dir);
        }
    }

    private function exerciseMatching(string $screen, string $store, bool $direct, bool $pooled): void
    {
        $s = $this->shipment->refresh();
        $body = ['mobile_action'=>'match','mass_g'=>4000,'revision'=>(int)$s->revision];
        $this->postJson($store,$body)->assertForbidden();
        config(['nwc_matching.enabled'=>true,'nwc_matching.automatic'=>true,'nwc_matching.mobile_checkins'=>true,
            'nwc_matching.hubs'=>[$s->branch_id=>['lat'=>-15.387,'lon'=>28.31] + ($direct ? ['rider_max_g'=>5000] : []) + ($pooled ? ['rider_pool'=>9001] : [])]]);
        if ($pooled) {
            $home = Branch::create(['name'=>'Rider base','email'=>'home@example.test','code'=>882,'user_id'=>$this->admin->id]);
            config(["nwc_matching.hubs.$home->id"=>['lat'=>-15.387,'lon'=>28.31,'rider_max_g'=>5000,'rider_pool'=>9001]]);
            DB::table('mobile_access_events')->where('user_id',$this->agent->id)->where('app','agent')->update(['branch_id'=>$home->id]);
        }
        $page = $this->get($screen)->assertOk()->assertSee('Automatic search queued');
        if ($s->paid) $page->assertSee('Check truck availability');
        $preview = ['mobile_action'=>'truck_preview','scenario'=>'customer_customer']+$body;
        $this->postJson($store,['scenario'=>'customer_warehouse']+$preview)->assertUnprocessable();
        $this->actingAs($this->driver)->postJson($store,$preview)->assertForbidden();
        $this->actingAs($this->admin);
        if ($s->paid) {
            DB::table('shipment_payment_receipts')->where('shipment_id',$s->id)->update(['refunded'=>true]);
            $this->postJson($store,$body)->assertStatus(409);
            DB::table('shipment_payment_receipts')->where('shipment_id',$s->id)->update(['refunded'=>false]);
        }
        $this->actingAs($this->driver)->postJson($store,$body)->assertForbidden();
        $this->actingAs($this->admin);
        $this->postJson($store,['revision'=>99]+$body)->assertStatus(409);
        $this->postJson($store,['mass_g'=>1]+$body)->assertStatus(409);
        $factory = Http::getFacadeRoot();
        $real = getenv('NWC_GO_REHEARSAL') === '1';
        $dir = sys_get_temp_dir().'/match-'.bin2hex(random_bytes(6));
        if (!$real) {
            mkdir($dir,0700);
            config(['nwc_matching.credentials'=>$dir]);
            file_put_contents($dir.'/nwc_rehearsal.json', json_encode(['tenant'=>'nwc_rehearsal',
                'planner'=>str_repeat('a',64),'fleet'=>str_repeat('b',64),'roster'=>str_repeat('c',64)]));
        }
        $class = \Modules\Cargo\Services\Mobile\CollectionPlanner::class;
        $this->app->instance($class, new $class(true));
        $rows = $ranked = $keys = [];
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(function ($request) use (&$rows,&$ranked,&$keys,$real,$direct) {
            if (isset($request['channels'])) return Http::response(['result'=>['responses'=>array_fill(0,count($request['channels']),['result'=>[]])]]);
            $this->assertTrue($request->hasHeader('X-Tenant','nwc_rehearsal'));
            $this->assertContains($request->url(),['http://127.0.0.1:9087/v1/plans','http://127.0.0.1:9087/v1/resources/bulk']);
            $data = json_decode($request->body(),true);
            if (isset($data[0])) {
                $rows[$data[0]['capability']] = $data[0]['id'];
                $reply = ['accepted'=>1];
            } else {
                $this->assertSame('dispatch.delivery',$data['profile']);
                if ($data['assignment_mode']==='employee_auto') {
                    $this->assertSame(-15.3665,$data['pickup']['lat']);
                    $this->assertSame(-15.4162,$data['destination']['lat']);
                    if (!$real) return Http::response(['search_complete'=>true,'state'=>'ranked','candidates'=>[['id'=>'private-truck']]]);
                } else {
                    $this->assertContains($data['mass_g'], [4000,6000]);
                    $this->assertSame(!$direct && str_starts_with($data['capability'],'agent_') ? -15.387 : -15.4162,$data['destination']['lat']);
                    $this->assertSame(str_starts_with($data['capability'],'agent_') ? -15.3665 : -15.387,$data['pickup']['lat']);
                    $keys[] = $request->header('Idempotency-Key')[0];
                    $candidates = $ranked[$data['capability']] ?? [$rows[$data['capability']]];
                    $reply = ['search_complete'=>true,'state'=>$candidates ? 'ranked' : 'NO_FEASIBLE_MATCH',
                        'candidates'=>array_map(fn ($id) => ['id'=>$id],$candidates)];
                }
            }
            if (!$real) return Http::response($reply);
            return \GuzzleHttp\Promise\Create::promiseFor((new \GuzzleHttp\Client)->send($request->toPsrRequest(),
                ['allow_redirects'=>false,'proxy'=>'','timeout'=>3,'http_errors'=>false]));
        });
        try {
            foreach ($direct ? ['agent'] : ['agent','driver'] as $role) {
                $this->ready($role);
                $grant = app(MobileAccess::class)->version($this->$role,$role);
                $path = 'matching/check-in';
                $frame = ['revision'=>1,'consent'=>true,'foreground'=>true,'accuracyMeters'=>8,
                    'latitude'=>-15.38,'longitude'=>28.31,'capturedAt'=>time()];
                $this->send($role,'GET','matching/capability')->assertOk()->assertJsonPath('data.enabled',false);
                $this->send($role,'POST',$path,$frame)->assertForbidden();
                config(['nwc_matching.fleet.'.$grant=>['capacity_g'=>5000,'vehicle'=>$role]]);
                $this->send($role,'GET','matching/capability')->assertOk()->assertExactJson([
                    'data'=>['enabled'=>true,'available'=>true,'revision'=>1]]);
                $consent = $this->send($role,'POST','matching/consent/start',[
                    'revision'=>1,'consent'=>true,'foreground'=>true])->assertOk()->json('data');
                // Legacy direct HTTP frames without a lease must fail closed.
                $this->send($role,'POST',$path,$frame)->assertUnprocessable();
                $frame['consentId'] = $consent['consentId'];
                $frame['capturedAt'] = time();
                foreach (['consent'=>false,'foreground'=>false,'accuracyMeters'=>($role === 'agent' ? 501 : 101),'capturedAt'=>time()-70,
                    'capacity_g'=>999999,'grant'=>999] as $field=>$value) {
                    $this->send($role,'POST',$path,[$field=>$value]+$frame)->assertUnprocessable();
                }
                $this->send($role,'POST',$path,['revision'=>2]+$frame)->assertStatus(409);
                $this->send($role,'POST',$path,$frame)->assertOk()->assertJsonPath('data.accepted',true)
                    ->assertJsonPath('data.consentId',$frame['consentId'])->assertJsonPath('data.revision',1)
                    ->assertJsonPath('data.expiresAt',$frame['capturedAt']+60);

            }
            $this->actingAs($this->admin);
            if ($direct) {
                $this->postJson($store,$body)->assertStatus(409);
                config(["nwc_matching.fleet.$grant.direct"=>true]);
                $matcher = app(\Modules\Cargo\Services\Mobile\DeliveryMatching::class);
                if ($pooled) {
                    $this->assertArrayHasKey('agent_9001',$rows);
                    config(['mobile_staging.linked_client_id'=>null]);
                    $this->postJson($store,$body)->assertStatus(409);
                    config(['mobile_staging.linked_client_id'=>$s->client_id]);
                    config(["nwc_matching.hubs.$home->id.rider_pool"=>9002]);
                    $this->assertTrue($matcher->unavailableNow(4000,'scooter',$s->branch_id));
                    $this->postJson($store,$body)->assertStatus(409);
                    config(["nwc_matching.hubs.$home->id.rider_pool"=>9001]);
                }
                $this->assertFalse($matcher->unavailableNow(4000,'scooter',$s->branch_id));
                $this->assertTrue($matcher->unavailableNow(5001,'scooter',$s->branch_id));
                $this->assertTrue($matcher->unavailableNow(4000,'cargo_van',$s->branch_id));
                $this->assertFalse($matcher::riderTrip($s,5001));
                $queued = DB::table('mobile_match_requests')->where('active_shipment',$s->id)->sole();
                (new \App\Jobs\MatchLocalShipment($queued->id))->handle(app(\Modules\Cargo\Services\Mobile\DeliveryMatching::class));
                $this->assertDatabaseHas('mobile_match_requests',['id'=>$queued->id,'state'=>'offered']);
                $this->assertDatabaseHas('mobile_assignments',['active_shipment'=>$s->id,'agent_grant'=>$grant,
                    'driver_grant'=>null,'driver_id'=>null]);
                $this->assertNull($s->refresh()->captain_id);
                return;
            }
            if (!$real) {
                $cache = \Illuminate\Support\Facades\Cache::getFacadeRoot();
                $agentScope = 'agent_'.$s->branch_id;
                $driverScope = 'driver_'.$s->branch_id;
                $agentId = $rows[$agentScope];
                $driverId = $rows[$driverScope];
                $agentRow = $cache->get('courier:'.$agentId);
                $driverRow = $cache->get('courier:'.$driverId);
                // The Driver also qualifies as an Agent. The best-ranked Agent
                // cannot be paired with this only Driver. An alternate can.
                $access = app(MobileAccess::class);
                $input = ['branch_id'=>$s->branch_id,'action'=>'grant','version'=>0,
                    'reason'=>'Matching regression fixture','confirm_link'=>1,'partner_organization'=>'Fixture'];
                $access->decide($this->admin,$this->driver->id,'agent',$input);
                $dual = $access->version($this->driver,'agent');
                DB::table('mobile_access_events')->where('id',$dual)->update(['engagement'=>null]);
                $dualId = hash_hmac('sha256','grant:'.$dual,config('app.key'));
                config(['nwc_matching.fleet.'.$dual=>['capacity_g'=>5000,'vehicle'=>'dual']]);
                DB::table('mobile_availability')->insert(['grant_id'=>$dual,'available'=>true,'revision'=>1,'updated_at'=>now()]);
                $issue = function (User $user, int $grant) {
                    $token = \Modules\CustomerPortalApi\Services\Portal\StagingDeviceGrant::issueOperational('agent',$user,$grant)['access_token'];
                    $old = $this->tokens['agent'];
                    $this->tokens['agent'] = $token;
                    try {
                        $lease = $this->send('agent','POST','matching/consent/start',[
                            'revision'=>1,'consent'=>true,'foreground'=>true])->assertOk()->json('data.consentId');
                        $this->send('agent','POST','matching/check-in',['revision'=>1,'consent'=>true,'foreground'=>true,
                            'latitude'=>-15.38,'longitude'=>28.31,'accuracyMeters'=>8,'capturedAt'=>time(),
                            'consentId'=>$lease])->assertOk();
                    } finally {
                        $this->tokens['agent'] = $old;
                    }
                };
                $issue($this->driver,$dual);
                $ranked[$agentScope] = [$dualId];
                $this->postJson($store,$body)->assertStatus(409);
                $this->assertNull($s->refresh()->captain_id);
                // Invalid device, expired row and stale availability revision cannot win.
                $ranked[$agentScope] = [$agentId];
                foreach ([['device'=>str_repeat('0',64)],['until'=>time()-1],['revision'=>999]] as $patch) {
                    $cache->put('courier:'.$agentId,$patch+$agentRow,60);
                    $this->postJson($store,$body)->assertStatus(409);
                    $this->assertNull($s->refresh()->captain_id);
                }
                $cache->put('courier:'.$agentId,$agentRow,60);
                // Distinct users sharing the same mapped vehicle are incompatible.
                config(['nwc_matching.fleet.'.$agentRow['grant']=>['capacity_g'=>5000,'vehicle'=>'driver']]);
                $cache->put('courier:'.$agentId,['vehicle'=>$driverRow['vehicle']]+$agentRow,60);
                $this->postJson($store,$body)->assertStatus(409);
                $this->assertNull($s->refresh()->captain_id);
                config(['nwc_matching.fleet.'.$agentRow['grant']=>['capacity_g'=>5000,'vehicle'=>'agent']]);
                $cache->put('courier:'.$agentId,$agentRow,60);
                // An existing assignment on a different shipment prevents an auto-offer.
                // The previous fixture offer was declined before this booking was created.
                $prior = DB::table('mobile_assignments')->find($this->id);
                DB::table('mobile_assignments')->where('id',$prior->id)
                    ->update(['active_shipment'=>$prior->shipment_id,'state'=>'assigned','expires_at'=>null]);
                $this->postJson($store,$body)->assertStatus(409);
                $this->assertNull($s->refresh()->captain_id);
                DB::table('mobile_assignments')->where('id',$prior->id)
                    ->update(['active_shipment'=>$prior->active_shipment,'state'=>$prior->state,'expires_at'=>$prior->expires_at]);
                // A revoked ranked grant is skipped, not a fatal 403 for all candidates.
                $revoked = User::create(['role'=>4,'verified'=>true,'name'=>'Revoked fixture',
                    'email'=>'revoked-match@example.test','password'=>bcrypt('fixture')]);
                $access->decide($this->admin,$revoked->id,'agent',$input);
                $revokedGrant = $access->version($revoked,'agent');
                $revokedId = hash_hmac('sha256','grant:'.$revokedGrant,config('app.key'));
                config(['nwc_matching.fleet.'.$revokedGrant=>['capacity_g'=>5000,'vehicle'=>'revoked']]);
                DB::table('mobile_access_events')->where('id',$revokedGrant)->update(['engagement'=>null]);
                DB::table('mobile_availability')->insert(['grant_id'=>$revokedGrant,'available'=>true,'revision'=>1,'updated_at'=>now()]);
                $issue($revoked,$revokedGrant);
                $access->decide($this->admin,$revoked->id,'agent',['action'=>'revoke','version'=>$revokedGrant]+$input);
                $ranked[$agentScope] = [$revokedId,$dualId,$agentId];
                // Queue and direct attempts must make new engine rounds.
                $this->assertSame(count($keys),count(array_unique($keys)));
            }
            $snapshot = $this->postJson($store,['pickup'=>['lat'=>1,'lon'=>1]]+$preview)->assertOk()->json();
            $this->assertSame(['resource','available'],array_keys($snapshot['legs'][0]));
            $this->assertSame('truck',$snapshot['legs'][0]['resource']);
            $this->assertNull($s->refresh()->captain_id);
            $this->postJson($store,['mass_g'=>6000]+$body)->assertStatus(409);
            $this->assertNull($s->refresh()->captain_id);
            $this->assertDatabaseMissing('mobile_assignments',['shipment_id'=>$s->id]);
            // Failure in the existing offer writer must roll back the newly selected captain too.
            DB::table('users')->where('id',$this->customer->id)->update(['verified'=>false]);
            $this->postJson($store,$body)->assertStatus(409);
            $this->assertNull($s->refresh()->captain_id);
            DB::table('users')->where('id',$this->customer->id)->update(['verified'=>true]);
            $waiting = DB::table('mobile_match_requests')->where('active_shipment',$s->id)->sole();
            $queue = app('queue')->connection('database');
            auth()->forgetGuards();
            $queued = $queue->pop('nwc-matching');
            $this->assertNotNull($queued);
            $queued->fire();
            $this->actingAs($this->admin);
            (new \App\Jobs\MatchLocalShipment($waiting->id))->handle(app(\Modules\Cargo\Services\Mobile\DeliveryMatching::class));
            $this->assertDatabaseHas('mobile_match_requests',['id'=>$waiting->id,'state'=>'offered']);
            $this->postJson($store,$body)->assertStatus(409);
            $this->assertEquals(Driver::sole()->id,$s->refresh()->captain_id);
            $this->assertDatabaseHas('mobile_assignments',['shipment_id'=>$s->id,'active_shipment'=>$s->id,
                'agent_grant'=>app(MobileAccess::class)->version($this->agent,'agent'),
                'driver_grant'=>app(MobileAccess::class)->version($this->driver,'driver')]);
            if (!$real) $this->assertSame(count($keys),count(array_unique($keys)));
        } finally {
            Http::swap($factory);
            if (!$real) {
                unlink($dir.'/nwc_rehearsal.json');
                rmdir($dir);
            }
        }
    }

    private function arrivalTrip(string $case, string $screen, string $store, $bill): void
    {
        $s = $this->shipment->refresh();
        $fare = DB::table('local_rider_fares')->sole();
        $total = (int) round($bill->total*100);
        $share = intdiv($total*2000+5000,10000);
        $this->assertSame($share,(int)$fare->share_minor);
        $this->assertDatabaseHas('mobile_match_requests',['active_shipment'=>$s->id,'state'=>'waiting']);
        $this->assertSame(1,DB::table('jobs')->where('queue','nwc-matching')->count());
        $this->send('customer','GET','dashboard')->assertJsonPath('data.deliveryStages.0.stage','matching');
        $internal = $case === 'internal';
        $id = $this->terms('agent',$internal ? ['engagement'=>'internal','mode'=>'exempt','minimum'=>0] : []);
        if (!$internal) $this->fund($id,$share+100);
        config(['customerportalapi.payment_provider'=>'lipila','lipila.base_url'=>'https://api.lipila.dev',
            'lipila.callback_url'=>'https://staging.newworldcargo.com/api/v1/payments/lipila/webhook','lipila.enabled'=>true,
            'lipila.secret_key'=>'fixture','lipila.webhook_secret'=>base64_encode(random_bytes(32))]);
        Http::fake(fn ($r) => Http::response(['referenceId'=>$r['referenceId'],'status'=>'Successful',
            'amount'=>$bill->total,'currency'=>'ZMW','type'=>'Collection']));
        $pay = function () use ($bill) {
            $this->withToken($this->tokens['customer'])->getJson('/api/v1/payments/invoices/'.$bill->id.'/checkout')->assertOk();
            return $this->postJson('/api/v1/payments/intents',['invoiceId'=>$bill->id,'method'=>'mobile-money',
                'phone'=>'+260977000000','idempotencyKey'=>(string) \Illuminate\Support\Str::uuid()]);
        };
        if ($case === 'prepay') $pay()->assertCreated();
        config(['nwc_matching.automatic'=>false]);
        $this->actingAs($this->admin);
        $this->exerciseMatching($screen,$store,true,false);
        $this->id = DB::table('mobile_assignments')->where('shipment_id',$s->id)->sole()->id;
        $path = "assignments/$this->id";
        $hold = $internal || $case === 'prepay' ? 0 : $share;
        $quote = $this->send('agent','GET','assignments')->assertOk()->json('data.items.0.floatQuote');
        $this->assertSame($hold,$quote['feeMinor']);
        $accept = ['action'=>'accept','revision'=>1,'float'=>['termsId'=>$id,'feeMinor'=>$hold]];
        if ($case === 'decline') {
            $this->action('agent','decline',1)->assertOk();
            $this->send('agent','GET','wallet')->assertJsonPath('data.reservedMinor',0);
            return;
        }
        if ($case === 'short') {
            DB::table('operator_entries')->where('terms_id',$id)->decrement('amount_minor',1);
            $this->send('agent','POST',"$path/actions",$accept)->assertStatus(409);
            $this->assertDatabaseCount('operator_work_terms',0);
            return;
        }
        $this->send('agent','POST',"$path/actions",$accept)->assertOk();
        $this->send('agent','GET','wallet')->assertJsonPath('data.reservedMinor',$hold);
        $this->action('agent','collect',2,$s->code)->assertOk();
        $direct = in_array($case,['cash_payment','airtel','dispute'],true);
        $collection = ['amountMinor'=>$total,'method'=>$case === 'airtel' ? 'airtel' : 'cash_payment'];
        $present = ['revision'=>3,'action'=>'present','reference'=>$s->code];
        if ($internal || $case === 'prepay') {
            $this->send('agent','POST',"$path/actions",$present+compact('collection'))->assertStatus(409);
        }
        if ($direct) $present['collection'] = $collection;
        $this->send('agent','POST',"$path/actions",$present)->assertOk();
        $confirm = ['received'=>true,'revision'=>4];
        if ($case !== 'prepay') $this->send('customer','POST',"$path/confirm",$confirm)->assertStatus(409);
        if ($direct) {
            $this->send('customer','GET','dashboard')->assertJsonPath('data.awaitingConfirmation.0.payment.status','confirm_collection');
            $this->send('customer','POST',"$path/confirm",$confirm+['collection'=>['amountMinor'=>1]+$collection])->assertStatus(409);
            $confirm['collection'] = $collection;
            $this->getJson('/api/v1/payments/invoices/'.$bill->id.'/checkout')->assertOk()->assertJsonPath('data.methods',[]);
            $this->postJson('/api/v1/payments/intents',['invoiceId'=>$bill->id,'method'=>'mobile-money',
                'phone'=>'+260977000000','idempotencyKey'=>(string) \Illuminate\Support\Str::uuid()])->assertUnprocessable();
            $this->assertDatabaseCount('shipment_payment_receipts',0);
            if ($case === 'dispute') {
                $this->reportIssue('agent','disputed_delivery',4)->assertOk();
                $this->send('customer','POST',"$path/confirm",$confirm)->assertStatus(409);
                $this->send('agent','GET','wallet')->assertJsonPath('data.reservedMinor',$share);
                $this->decideIssue('authorize_return',5)->assertStatus(422);
                $this->actingAs($this->admin)->postJson(route('shipments.dispatch.store',$s->id),[
                    'mobile_action'=>'incident','assignment'=>$this->id,'revision'=>5,'decision'=>'authorize_return',
                    'collection_resolved'=>true,'note'=>'Customer verified cash returned',
                ])->assertRedirect();
                return;
            }
        } elseif ($case !== 'prepay') {
            $pay()->assertCreated();
        }
        for ($i=0;$i<2;$i++) $this->send('customer','POST',"$path/confirm",$confirm)->assertOk()->assertJsonPath('data.state','delivered');
        $this->assertDatabaseCount('shipment_payment_receipts',1);
        $this->assertSame(1,(int)$s->refresh()->paid);
        $this->assertSame('completed',$bill->fresh()->status);
        $this->assertDatabaseHas('local_rider_fares',['method'=>$direct ? $case : 'app']);
        if ($direct) {
            $confirm['collection']['amountMinor']++;
            $this->send('customer','POST',"$path/confirm",$confirm)->assertStatus(409);
        }
        $this->send('agent','GET','wallet')->assertJsonPath('data.reservedMinor',0)
            ->assertJsonPath('data.availableMinor',$internal ? 0 : ($direct ? 100 : $share+100))
            ->assertJsonPath('data.pendingCommissionMinor',$direct || $internal ? 0 : $total-$share);
        $report = app(\Modules\Reports\Services\FinancialOverview::class)->report(now()->subDay(),now());
        $this->assertSame($internal ? $total : $share,$report['contribution']);
        $this->assertSame(0,$report['missingReceipts']);
        $this->assertSame(0,$this->reconciliation()['rows']['delivery']['mismatched']);
    }

    public function bookingPricing(): array
    {
        $arrival = [];
        foreach (['cash_payment','airtel','app','prepay','decline','dispute','internal','short'] as $case) {
            $arrival['arrival '.$case] = [true,false,true,false,false,true,false,$case];
        }
        return $arrival + ['percentage float decline'=>[false,false,false,true], 'manual override'=>[true,false,true,false,true], 'pooled rider'=>[true,false,true,false,false,true,true], 'direct rider'=>[true,false,true,false,false,true], 'automatic team'=>[true,false,true], 'staff price'=>[false], 'signed local quote'=>[true], 'isolated live gateway'=>[false, true], 'missed callback'=>[true, true]];
    }

    /** @dataProvider bookingPricing */
    public function test_native_booking_enters_staff_review_and_dispatch_before_mobile_confirmation(bool $priced, bool $live = false, bool $auto = false, bool $percentageDecline = false, bool $manual = false, bool $direct = false, bool $pooled = false, ?string $arrival = null): void
    {
        if ($arrival) config(['nwc_matching.rider_payment'=>'arrival']);
        if ($auto) $this->action('agent','decline',1)->assertOk();
        if ($pooled) {
            $client = Client::where('user_id',$this->customer->id)->sole();
            $this->customer->forceFill(['role'=>User::ADMIN,'email_verified_at'=>now()])->saveOrFail();
            DB::table('staging_customer_credentials')->insert(['id'=>$this->customer->id,'client_id'=>$client->id,
                'email'=>$this->customer->email,'password'=>bcrypt('customer-only')]);
            config(['mobile_staging.linked_client_id'=>$client->id]);
            $session = \Modules\CustomerPortalApi\Models\StagingCustomerCredential::resolve($this->customer)->issue();
            $this->tokens['customer'] = $session['token'];
            $this->csrf = $session['csrfToken'];
        }
        if ($priced) {
            \Modules\Cargo\Entities\ShipmentSetting::create(['key'=>'mobile_pricing_local_advance_enabled','value'=>'1']);
            config(['customerportalapi.booking_pricing.services.local.base_fee'=>55,
                'customerportalapi.booking_pricing.services.local.per_km'=>6]);
        }
        $country = Country::create(['name' => 'Zambia', 'iso3' => 'ZMB', 'iso2' => 'ZM',
            'latitude' => 0, 'longitude' => 0, 'covered' => 1]);
        State::create(['name' => 'Lusaka', 'country_id' => $country->id, 'covered' => 1]);
        $this->withToken($this->tokens['customer'])->withHeader('X-CSRF-Token', $this->csrf);
        $request = ['service' => 'local', 'bookingType' => 'local_delivery',
            'pickup' => ['city' => 'Lusaka', 'latitude' => -15.3665, 'longitude' => 28.3206],
            'destination' => ['city' => 'Lusaka', 'latitude' => -15.4162, 'longitude' => 28.3074],
            'cargo' => ['items' => [], 'totalWeight' => 4, 'fragile' => false]];
        if ($auto) {
            $factory = Http::getFacadeRoot();
            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::fake(['https://routes.googleapis.com/directions/v2:computeRoutes'=>Http::response([
                'routes'=>[['distanceMeters'=>8250,'duration'=>'1201s']]])]);
            $file = tempnam(sys_get_temp_dir(),'routing-');
            file_put_contents($file,str_repeat('x',32));
            config(['nwc_routes.provider'=>'google','nwc_routes.key_file'=>$file,'nwc_routes.socket'=>'']);
            $request['distanceKm'] = 1;
            try {
                $quote = $this->postJson('/api/v1/bookings/quote',$request)->assertCreated()
                    ->assertJsonPath('data.distanceKm',8.25)->assertJsonPath('data.estimatedDurationMinutes',21);
            } finally {
                Http::swap($factory);
                unlink($file);
            }
        } else {
            $quote = $this->postJson('/api/v1/bookings/quote', $request)->assertCreated();
        }
        $draft = $this->postJson('/api/v1/shipment-drafts', ['payload' => [
            'service' => 'local',
            'form' => ['pickup' => 'Roma, Lusaka', 'destination' => 'Longacres, Lusaka',
                'pickupLatitude' => -15.3665, 'pickupLongitude' => 28.3206,
                'destinationLatitude' => -15.4162, 'destinationLongitude' => 28.3074,
                'pickupBranchId' => (string) $this->shipment->branch_id, 'recipient' => 'Test recipient', 'phone' => '+260970000000'],
            'cargoRows' => [['name' => 'Box', 'quantity' => 1]],
            'pricing' => ['request' => $request, 'quotePayload' => $quote->json('data.quotePayload'),
                'quoteSignature' => $quote->json('data.quoteSignature'), 'quoteSource' => 'server'],
        ]])->assertCreated();
        $this->postJson('/api/v1/shipment-drafts/'.$draft->json('data.id').'/submit')->assertCreated();
        $this->getJson('/api/v1/bookings?per_page=50')->assertOk()->assertJsonPath('data.0.status', 'pending');
        $this->getJson('/api/v1/mobile/customer/dashboard')->assertJsonPath('data.pendingBookings', 1);
        $booking = OnlineBookingRequest::sole();
        $this->getJson('/api/v1/bookings/'.$booking->id)->assertOk()
            ->assertJsonPath('data.routePoints.pickup.latitude', -15.3665)
            ->assertJsonPath('data.routePoints.destination.longitude', 28.3074);
        $this->assertNull($booking->shipment_id);
        $this->withSession(['_token'=>$this->csrf]);
        session()->save();
        $this->withCredentials()->withCookie(config('session.cookie'),session()->getId());
        $convert = route('shipments.online-bookings.convert', $booking->id);
        $this->actingAs($this->driver)->postJson($convert)->assertForbidden();
        $id = $this->actingAs($this->admin)->postJson($convert)->assertOk()->json('shipment.id');
        $this->shipment = Shipment::findOrFail($id);
        $this->assertSame($this->shipment->id, $booking->fresh()->shipment_id);
        // Keep external notification listeners out of the isolated rehearsal.
        \Illuminate\Support\Facades\Event::fake([ShipmentAction::class]);
        $approve = route('shipments.action', Shipment::APPROVED_STATUS);
        $this->actingAs($this->driver)->postJson($approve, ['ids'=>[$id]])->assertForbidden();
        $this->actingAs($this->admin)->post($approve, ['ids'=>[$id]])->assertRedirect();
        $this->assertEquals(Shipment::APPROVED_STATUS, $this->shipment->refresh()->status_id);
        \Illuminate\Support\Facades\Event::assertDispatched(ShipmentAction::class);
        $this->postJson(route('shipments.dispatch.store', $id), $auto ? [] : ['driver_id'=>Driver::sole()->id])->assertOk();
        $store = route('shipments.dispatch.store',$this->shipment->id);
        $screen = route('shipments.dispatch.index',['mobile'=>$this->shipment->id]);
        $summary = app(\Modules\CustomerPortalApi\Services\ShipmentPaymentSummary::class)->forShipment($this->shipment);
        $this->assertFalse($summary['canPrepareCheckout']);
        $this->assertSame('ZMW',$summary['total']['currency']);
        $this->assertSame((int) round($booking->quoted_amount*100),$summary['total']['amountMinor']);
        $this->assertNull(app(\Modules\CustomerPortalApi\Services\CustomerShipmentBill::class)->quote($this->shipment));
        if ($auto) {
            if (!\Illuminate\Support\Facades\Schema::hasTable('jobs')) {
                DB::statement('CREATE TABLE jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, queue TEXT, payload TEXT,
                    attempts INTEGER, reserved_at INTEGER, available_at INTEGER, created_at INTEGER)');
            }
            config(['nwc_matching.enabled'=>true,'nwc_matching.automatic'=>true,
                'nwc_matching.hubs'=>[$this->shipment->branch_id=>['lat'=>-15.387,'lon'=>28.31] + ($direct ? ['rider_max_g'=>5000] : []) + ($pooled ? ['rider_pool'=>9001] : [])]]);
            $hubs = config('nwc_matching.hubs');
            $branch = $this->shipment->branch_id;
            config(['nwc_matching.hubs'=>[$branch=>['lat'=>0,'lon'=>0]]]);
            $this->assertFalse(\Modules\Cargo\Services\Mobile\DeliveryMatching::enabled($branch));
            config(['nwc_matching.hubs'=>$hubs + [9999=>['lat'=>-15.4301,'lon'=>28.2802]]]);
            $this->assertTrue(\Modules\Cargo\Services\Mobile\DeliveryMatching::enabled(9999));
            $this->assertFalse(\Modules\Cargo\Services\Mobile\DeliveryMatching::enabled(9998));
            $this->actingAs($this->admin)->get($screen)->assertOk()->assertSee('name="auto_dispatch" value="1" checked', false);
        }
        $this->actingAs($this->admin)->get($screen)->assertOk()->assertSee('Issue invoice');
        $price = $priced ? $booking->quoted_amount : ($percentageDecline ? '40.04' : '100.00');
        $this->assertGreaterThan(0,(float) $price);
        $issue = ['mobile_action'=>'bill','price'=>$price,'confirm'=>1];
        if ($manual) $issue['auto_dispatch'] = 0;
        $offer = ['mobile_action'=>'offer','last_job'=>0,'driver_id'=>Driver::sole()->id,'agent'=>$this->agent->id,
            'position'=>1,'minutes'=>30,'revision'=>(int) $this->shipment->fresh()->revision];
        if (!$auto) $this->postJson($store,$offer)->assertStatus(409);
        $this->actingAs($this->driver)->postJson($store,$issue)->assertForbidden();
        $this->actingAs($this->admin);
        if ($priced) $this->postJson($store,['price'=>'1.00']+$issue)->assertUnprocessable();
        $this->post($store,$issue)->assertSessionHasNoErrors()->assertRedirect($screen);
        $this->postJson($store,$issue)->assertUnprocessable();
        $bill = \App\Models\Transxn::sole();
        if ($arrival) {
            $this->arrivalTrip($arrival,$screen,$store,$bill);
            return;
        }
        if ($auto) {
            $this->assertSame($manual ? 0 : 1, DB::table('mobile_match_requests')->where('state','awaiting_payment')->count());
            $queue = ['mobile_action'=>'queue_match','mass_g'=>4000,'revision'=>(int)$this->shipment->fresh()->revision];
            $this->get($screen)->assertOk()->assertSee($manual ? 'Auto-match for 15 minutes' : 'Automatic search queued');
            $this->postJson($store,$queue)->assertRedirect($screen);
            $this->postJson($store,$queue)->assertRedirect($screen);
            $this->assertSame(0,DB::table('jobs')->where('queue','nwc-matching')->count());
            $waiting = DB::table('mobile_match_requests')->sole();
            $matching = app(\Modules\Cargo\Services\Mobile\DeliveryMatching::class);
            $job = new \App\Jobs\MatchLocalShipment($waiting->id);
            $job->handle($matching);
            $this->assertDatabaseHas('mobile_match_requests',['id'=>$waiting->id,'state'=>'awaiting_payment']);
            $this->get($screen)->assertOk()->assertSee('Cancel search');
            $this->postJson($store,['mobile_action'=>'cancel_match','request_id'=>$waiting->id])->assertRedirect($screen);
            $job->handle($matching);
            $this->assertDatabaseHas('mobile_match_requests',['id'=>$waiting->id,'state'=>'cancelled']);
            $this->postJson($store,$queue)->assertRedirect($screen);
            if ($pooled) $this->travel(21)->minutes();
            config(['nwc_matching.automatic'=>false]);
        }
        if (!$auto) $this->postJson($store,$offer)->assertStatus(409);
        config(['customerportalapi.payment_provider'=>'lipila','lipila.base_url'=>'https://api.lipila.dev',
            'lipila.callback_url'=>'https://staging.newworldcargo.com/api/v1/payments/lipila/webhook','lipila.enabled'=>true,
            'lipila.secret_key'=>'fixture','lipila.webhook_secret'=>base64_encode(random_bytes(32))]);
        if ($live) $this->configureLiveCollections();
        $settled = !$live;
        $fundingId = null;
        Http::fake(function ($request) use ($price, &$settled, &$fundingId) {
            if (isset($request['channels'])) $this->published[] = $request->data();
            if (isset($request['channels'])) return Http::response(['result'=>['responses'=>array_fill(0,count($request['channels']),['result'=>[]])]]);
            return Http::response(['referenceId'=>$request['referenceId'],'status'=>$settled ? 'Successful' : 'Pending',
                'amount'=>$request['referenceId'] === $fundingId ? '10.00' : $price,'currency'=>'ZMW','type'=>'Collection']);
        });
        $this->withToken($this->tokens['customer']);
        $base = '/api/v1/payments/invoices/'.$bill->id;
        $trace = ['id' => $bill->id, 'assignment' => null, 'steps' => []];
        if ($pooled) {
            $this->getJson('/api/v1/payments/invoices/999999/checkout')->assertForbidden();
            $this->postJson('/api/v1/payments/intents',['invoiceId'=>999999])->assertForbidden();
            $this->withHeader('X-CSRF-Token','invalid')->postJson('/api/v1/payments/intents',['invoiceId'=>$bill->id])->assertStatus(419);
            $this->withHeader('X-CSRF-Token',$this->csrf);
            $this->postJson('/api/v1/payments/intents',['invoiceId'=>$bill->id,'method'=>'card'])->assertUnprocessable();
        }
        $this->getJson($base.'/intent')->assertOk()->assertJsonPath('data', null);
        $trace['checkout'] = $this->getJson($base.'/checkout')->assertOk()
            ->assertJsonPath('data.methods', ['mobile-money'])->json('data');
        $trace['payment'] = ['invoiceId' => $bill->id, 'method' => 'mobile-money',
            'phone' => '+260977000000', 'idempotencyKey' => (string) \Illuminate\Support\Str::uuid()];
        if ($live) {
            $this->postJson('/api/v1/payments/intents', ['phone' => 'bad'] + $trace['payment'])->assertUnprocessable();
            Http::assertNothingSent();
        }
        $created = $this->postJson('/api/v1/payments/intents', $trace['payment'])->assertCreated()
            ->assertJsonPath('data.status', $live ? 'processing' : 'succeeded');
        if ($live) {
            $settled = true;
            $url = '/api/v1/payments/lipila/webhook';
            $event = ['referenceId' => $created->json('data.id'), 'type' => 'Collection',
                'status' => 'Successful', 'amount' => $price, 'currency' => 'ZMW', 'paymentType' => $priced ? 'ZamtelKwacha' : 'ZamtelMoney'];
            $this->postJson($url, $event)->assertUnauthorized();
            $this->assertDatabaseCount('shipment_payment_receipts', 0);
            if ($priced) {
                DB::table('staging_live_collections')->update(['next_check_at' => now()->subMinute()]);
                \Modules\CustomerPortalApi\Models\PortalPaymentIntent::where('intent_id', $event['referenceId'])
                    ->update(['last_checked_at' => now()->subMinute()]);
                $this->artisan('payments:reconcile-mobile')->assertExitCode(0);
                $this->assertDatabaseCount('shipment_payment_receipts', 1);
            }
            $time = (string) time();
            $signature = hash_hmac('sha256', 'trial.'.$time.'.'.json_encode($event),
                base64_decode(config('lipila.staging_live.webhook_secret')), true);
            $headers = ['webhook-id' => 'trial', 'webhook-timestamp' => $time,
                'webhook-signature' => 'v1,'.base64_encode($signature)];
            $this->postJson($url, $event, $headers)->assertOk();
            $this->postJson($url, $event, $headers)->assertOk();
            $this->assertDatabaseCount('payment_webhook_events', 1);
            $this->artisan('payments:reconcile-mobile --report')->expectsOutput('customer succeeded 1')->assertExitCode(0);
            $this->assertDatabaseCount('staging_live_collections', 1);
            Http::assertSent(fn ($request) => $request->url() === 'https://blz.lipila.io/api/v1/collections/mobile-money');
        }
        if ($auto) {
            $pending = DB::table('mobile_match_requests')->where('active_shipment',$this->shipment->id)->sole();
            $this->assertSame('waiting',$pending->state);
            $this->assertGreaterThan(now()->addMinutes(14)->toDateTimeString(),$pending->expires_at);
            DB::transaction(fn () => \Modules\Cargo\Services\Mobile\DeliveryMatching::paymentConfirmed($this->shipment->fresh()));
            $this->assertSame(1,DB::table('jobs')->where('queue','nwc-matching')->count());
        }
        $trace['intent'] = $this->getJson($base.'/requests/'.$trace['payment']['idempotencyKey'])
            ->assertOk()->assertJsonPath('data.status', 'succeeded')->json('data');
        $this->assertSame($created->json('data.id'), $trace['intent']['id']);
        $this->getJson($base.'/intent')->assertOk()->assertJsonPath('data.id', $trace['intent']['id']);
        $this->assertSame($live ? 'zamtel' : null, $trace['intent']['confirmedNetwork']);
        $this->assertSame($live ? 'Mobile money · Zamtel' : 'Mobile money', $trace['intent']['paymentMethodLabel']);
        $this->assertNull($trace['intent']['selectedNetwork']);
        $trace['invoice'] = $this->getJson('/api/v1/invoices/'.$bill->id)->assertOk()->assertJsonPath('data.status', 'paid')->json('data');
        $this->terms('agent', $percentageDecline
            ? ['mode'=>'percentage','fee_bps'=>1250]
            : ['mode'=>'fixed','fee'=>500,'commission_bps'=>1000]);
        $trace['walletBefore'] = $this->send('agent','GET','wallet')->assertOk()
            ->assertJsonPath('data.reasonCode','FLOAT_REQUIRED')->json('data');
        $trace['funding'] = ['phone'=>'260977000000','amountMinor'=>1000,'requestId'=>(string) \Illuminate\Support\Str::uuid()];
        $trace['purchase'] = $this->send('agent','POST','wallet/purchases',$trace['funding'])
            ->assertOk()->assertJsonPath('data.status','pending')->json('data');
        $fundingId = $trace['purchase']['id'];
        $this->send('agent','POST','wallet/purchases',$trace['funding'])->assertJsonPath('data.id',$fundingId);
        $trace['walletPending'] = $this->send('agent','GET','wallet')->assertOk()
            ->assertJsonPath('data.pendingPurchase.id',$fundingId)->assertJsonPath('data.availableMinor',0)->json('data');
        $trace['credit'] = $this->send('agent','POST',"wallet/purchases/$fundingId/verify")->assertOk()
            ->assertJsonPath('data.status','credited')->json('data');
        $this->send('agent','POST',"wallet/purchases/$fundingId/verify")->assertJsonPath('data.status','credited');
        $trace['walletCredited'] = $this->send('agent','GET','wallet')->assertOk()
            ->assertJsonPath('data.pendingPurchase',null)->assertJsonPath('data.availableMinor',1000)->json('data');
        $collections = Http::recorded(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/collections/mobile-money'));
        $this->assertSame([$trace['intent']['id'], $fundingId],
            $collections->map(fn ($pair) => $pair[0]['referenceId'])->values()->all());
        $this->terms('driver',['mode'=>'exempt','engagement'=>'internal','minimum'=>0,'commission'=>250]);
        $this->actingAs($this->admin);
        DB::table('shipment_payment_receipts')->where('shipment_id',$this->shipment->id)->update(['refunded'=>true]);
        if (!$auto) $this->postJson($store,$offer)->assertStatus(409);
        DB::table('shipment_payment_receipts')->where('shipment_id',$this->shipment->id)->update(['refunded'=>false]);
        $clearance = fn () => \Modules\Cargo\Services\Mobile\LocalDeliveryBill::cleared($this->shipment->fresh());
        $this->assertTrue($clearance());
        $details = $bill->fresh()->online_payment_details;
        DB::table('transxns')->where('id', $bill->id)->update(['online_payment_details'=>json_encode(['source'=>'other'] + $details)]);
        $this->assertFalse($clearance());
        DB::table('transxns')->where('id', $bill->id)->update(['online_payment_details'=>json_encode($details)]);
        $draftQuery = DB::table('customer_portal_shipment_drafts')->where('shipment_id', $this->shipment->id);
        $draftQuery->update(['status'=>'draft']);
        $this->assertFalse($clearance());
        $draftQuery->update(['status'=>'submitted']);
        $this->assertTrue($clearance());
        if ($auto) {
            $this->exerciseMatching($screen,$store,$direct,$pooled);
        } else {
            $this->get($screen)->assertOk()->assertSee('Send mobile offer');
            $this->post($store,$offer)->assertSessionHasNoErrors()->assertRedirect($screen);
            $this->postJson($store,$offer)->assertStatus(409);
        }
        $this->get(route('shipments.dispatch.index'))->assertOk()->assertSee('Mobile · Agent offer');
        $this->id = DB::table('mobile_assignments')->where('shipment_id',$this->shipment->id)->sole()->id;
        if (!$auto) {
            $this->ready('agent');
            $this->ready('driver');
        }
        if ($percentageDecline) {
            $quote = collect($this->send('agent','GET','assignments')->assertOk()->json('data.items'))->firstWhere('id', $this->id)['floatQuote'];
            $this->assertSame(501, $quote['feeMinor']); // 12.5% of 4004 minor units rounds up.
            $this->send('agent','POST',"assignments/$this->id/actions",['action'=>'accept','revision'=>1,'float'=>$quote])->assertOk();
            $this->assertSame(0, $this->reconciliation()['rows']['delivery']['expected']);
            $this->assertFalse($this->reconciliation()['balanceWarning']);
            $this->send('agent','GET','wallet')->assertJsonPath('data.availableMinor',499);
            $this->action('driver','decline',2)->assertOk();
            $stages = $this->send('customer', 'GET', 'dashboard')->assertOk()->json('data.deliveryStages');
            $this->assertNull(collect($stages)->firstWhere('shipmentId', (string) $this->shipment->id));
            $this->send('agent','GET','wallet')->assertJsonPath('data.availableMinor',1000);
            $this->assertDatabaseCount('operator_entries',1);
            return;
        }
        $trace['assignment'] = $this->id;
        foreach (['partial', 'full'] as $type) {
            try {
                app(\App\Services\RefundService::class)->applyRefund($this->shipment->fresh(), 1, $type, 'Fixture');
                $this->fail('An active assignment must not be refunded');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('active mobile delivery', $e->getMessage());
            }
        }
        $this->assertDatabaseHas('transxns', ['id'=>$bill->id, 'status'=>'completed']);
        $this->assertDatabaseHas('shipment_payment_receipts', ['shipment_id'=>$this->shipment->id, 'refunded'=>false]);
        // Model time between dispatch and pickup. All three simulated devices
        // share a test IP, including the extra dashboard reads at each transition.
        $this->travel(61)->seconds();
        $trace['clock'] = now()->getTimestamp() * 1000;
        $trace['label'] = $this->shipment->code;
        $step = function (string $role, string $action) use (&$trace) {
            $manifest = $this->send($role, 'GET', 'assignments?page=1')->assertOk()->json('data');
            $item = collect($manifest['items'])->firstWhere('id', $this->id);
            $this->assertContains($action, $item['actions']);
            if (($item['deliveryMode'] ?? '') === 'direct_rider' && $action === 'present') {
                $this->assertSame('agent',$item['custodian']);
                $this->assertSame('delivery',$item['stop']['kind']);
                $this->assertContains('delivery_failed',$item['reportableIssues']);
            }
            $body = ['action' => $action, 'revision' => count($trace['steps']) + 1];
            if ($action === 'accept') {
                $body['float'] = array_intersect_key($item['floatQuote'], ['termsId' => true, 'feeMinor' => true]);
            } else {
                $body['reference'] = $this->shipment->code;
            }
            // An external reversal or back-office mismatch must stop the next
            // physical transition without changing assignment revision or fees.
            $receipts = DB::table('shipment_payment_receipts')->where('shipment_id', $this->shipment->id);
            $receipts->update(['refunded'=>true]);
            $before = DB::table('operator_entries')->count();
            $this->send($role, 'POST', "assignments/$this->id/actions", $body)->assertStatus(409);
            $this->assertDatabaseHas('mobile_assignments', ['id'=>$this->id, 'revision'=>$body['revision'], 'state'=>$item['state']]);
            $this->assertSame($before, DB::table('operator_entries')->count());
            $receipts->update(['refunded'=>false]);
            $result = $this->send($role, 'POST', "assignments/$this->id/actions", $body)->assertOk()->json('data');
            $activity = $this->send($role, 'GET', 'activity?after=0')->assertOk()->json('data');
            $event = collect($activity['events'])->firstWhere('receipt', $result['receipt']);
            $this->assertSame($this->id, $event['assignmentId']);
            $this->assertSame($role, $event['actor']);
            $this->assertSame($body['revision'] + 1, $event['revision']);
            $ack = null;
            if ($action === 'accept') {
                $receipts = collect($activity['events'])->where('notification',true)->pluck('receipt')->all();
                $ack = $this->send($role, 'POST', 'activity/read', compact('receipts'))->assertOk()->json('data');
            }
            $stages = $this->send('customer', 'GET', 'dashboard')->assertOk()->json('data.deliveryStages');
            $stage = collect($stages)->firstWhere('shipmentId', (string) $this->shipment->id);
            $this->assertSame($result['state'] === 'driver_offer' ? 'searching' : $result['state'], $stage['stage'] ?? null);
            $trace['steps'][] = compact('role', 'manifest', 'body', 'result', 'activity', 'ack', 'stages');
            return $item['floatQuote'] ?? null;
        };
        $estimate = $step('agent', 'accept');
        $this->send('agent','GET','wallet')->assertJsonPath('data.reservedMinor',500);
        $courier = $direct ? 'agent' : 'driver';
        $revision = $direct ? 3 : 6;
        if ($direct) {
            $this->action('driver','accept',2)->assertNotFound();
        } else {
            $step('driver', 'accept');
        }
        $step('agent', 'collect');
        if (!$direct) {
            $step('agent', 'release');
            $step('driver', 'receive');
        } else {
            $this->action('agent','release',3)->assertStatus(409);
        }
        // Allow travel between pickup and delivery. The simulated devices share
        // one IP and exercise both rejected and successful scans at every stop.
        $this->travel(61)->seconds();
        $this->configureRealtime();
        $this->send($courier,'POST','current-stop/start',['assignmentId'=>$this->id,'revision'=>$revision])->assertOk()
            ->assertJsonPath('data.currentStop.kind','delivery');
        $path = "assignments/$this->id/location";
        $requestId = $this->send('customer','POST',"$path/request")->assertOk()->json('data.requestId');
        $this->send($courier,'POST',"$path/reply",compact('requestId')+['decision'=>'share','consent'=>true,
            'latitude'=>-15.4162,'longitude'=>28.3074,'capturedAt'=>now()->timestamp,'accuracyMeters'=>12,'foreground'=>true])->assertOk();
        $this->send('customer','POST',"$path/read",['envelope'=>$this->published[1]['data']['envelope']])->assertOk()->assertJsonPath('data.longitude',28.307);
        $step($courier, 'present');
        $trace['awaiting'] = $this->send($courier,'GET','assignments?page=1')->assertOk()->json('data');
        $this->assertDatabaseCount('operator_entries', 1);
        $trace['dashboard'] = $this->send('customer', 'GET', 'dashboard')->assertOk()->json('data');
        $confirmPath = "assignments/$this->id/confirm";
        $this->send('customer', 'POST', $confirmPath, ['received'=>false,'revision'=>$revision+1])->assertUnprocessable();
        $this->send('customer', 'POST', $confirmPath, ['received'=>true,'revision'=>$revision])->assertStatus(409);
        $this->assertDatabaseHas('mobile_assignments', ['id'=>$this->id,'state'=>'awaiting_customer','revision'=>$revision+1]);
        $this->assertDatabaseCount('operator_entries', 1);
        $trace['confirm'] = ['received' => true, 'revision' => $revision+1];
        DB::table('shipment_payment_receipts')->where('shipment_id',$this->shipment->id)->update(['refunded'=>true]);
        $this->send('customer', 'POST', $confirmPath, $trace['confirm'])->assertStatus(409);
        $this->assertDatabaseHas('mobile_assignments', ['id'=>$this->id,'state'=>'awaiting_customer','revision'=>$revision+1]);
        $this->assertDatabaseCount('operator_entries', 1);
        DB::table('shipment_payment_receipts')->where('shipment_id',$this->shipment->id)->update(['refunded'=>false]);
        for ($i = 0; $i < 2; $i++) {
            $trace['receipts'][] = $this->send('customer', 'POST', $confirmPath, $trace['confirm'])
                ->assertOk()->assertJsonPath('data.state', 'delivered')->json('data');
        }
        $this->assertSame($trace['receipts'][0]['receipt'], $trace['receipts'][1]['receipt']);
        $this->assertSame(1, DB::table('mobile_dispatch_events')->where('assignment_id',$this->id)
            ->where('action','confirm')->count());
        $trace['confirmation'] = $this->send('customer', 'GET', "assignments/$this->id/confirmation?revision=".($revision+1))
            ->assertOk()->assertExactJson(['data'=>$trace['receipts'][0] + ['shipmentId'=>$this->shipment->id]])->json('data');
        $trace['profileId'] = $this->getJson('/api/v1/profile')->assertOk()->json('data.id');
        $trace['completedDashboard'] = $this->send('customer', 'GET', 'dashboard')
            ->assertOk()->assertJsonCount(0, 'data.awaitingConfirmation')->json('data');
        if ($direct) {
            $this->assertSame($this->id, $trace['completedDashboard']['ratingDue']['id']);
            $this->send('customer','POST',"assignments/$this->id/rating",['stars'=>5])->assertOk();
            $this->assertDatabaseHas('mobile_assignments',['id'=>$this->id,'driver_grant'=>null,'rider_stars'=>5]);
        }
        $trace['evidence'] = $this->getJson('/api/v1/shipments/'.$this->shipment->id.'/proof-of-delivery')
            ->assertOk()->json('data');
        if ($pooled) {
            // The linked customer session still cannot change the underlying staff account.
            $this->patchJson('/api/v1/profile',['firstName'=>'Changed'])->assertForbidden();
            $this->getJson('/api/v1/shipments/'.$this->shipment->id.'/proof-of-delivery-document')->assertForbidden();
            $this->postJson('/api/v1/notifications/read-all')->assertForbidden();
        } else {
            $trace['proofDocument'] = $this->getJson('/api/v1/shipments/'.$this->shipment->id.'/proof-of-delivery-document')
                ->assertOk()->json('data');
            $this->assertStringContainsString($trace['receipts'][0]['receipt'], $trace['proofDocument']['content']);
            $trace['notices'] = $this->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(2, 'data')->json('data');
            $trace['read'] = $this->patchJson('/api/v1/notifications/'.$trace['notices'][0]['id'].'/read')->assertOk()->json('data');
            $this->postJson('/api/v1/notifications/read-all')->assertNoContent();
        }
        if (!$direct && !$live && ($file = getenv('NWC_MOBILE_FIXTURES'))) {
            file_put_contents($file.($priced ? '.signed' : '.manual'), json_encode($trace, JSON_THROW_ON_ERROR));
        }
        $this->send('customer','POST',"$path/request")->assertNotFound();
        $this->getJson('/api/v1/shipments/'.$this->shipment->id)->assertOk()->assertJsonPath('data.status','delivered');
        $this->send('driver','GET','wallet')->assertJsonPath('data.pendingCommissionMinor',$direct ? 0 : 250);
        $this->send('agent','GET','wallet')->assertJsonPath('data.reservedMinor',0)->assertJsonPath('data.availableMinor',500)
            ->assertJsonPath('data.pendingCommissionMinor',$estimate['commissionMinor']);
        $this->assertDatabaseCount('shipment_payment_receipts', 1);
        $receipt = DB::table('shipment_payment_receipts')->sole();
        $intent = \Modules\CustomerPortalApi\Models\PortalPaymentIntent::sole();
        $this->assertSame((int) $bill->id, (int) $intent->invoice_id);
        $this->assertSame($receipt->id, (int) $intent->receipt_id);
        $this->assertSame($this->shipment->id, $receipt->shipment_id);
        $this->assertSame('ZMW', $receipt->currency);
        $this->assertSame((int) round($price * 100), (int) round($receipt->amount * 100));
        $agentLedger = $this->reconciliation();
        $driverLedger = $this->reconciliation('driver');
        $this->assertSame(-500, $agentLedger['rows']['delivery']['expected']);
        $this->assertSame(0, $agentLedger['rows']['delivery']['mismatched']);
        $this->assertSame($estimate['commissionMinor'], $agentLedger['rows']['commission_pending']['expected']);
        $this->assertSame(0, $agentLedger['issues']);
        $this->assertSame($direct ? 0 : 250, $driverLedger['commission']);
        $overview = app(\Modules\Reports\Services\FinancialOverview::class)->report(now()->subDay(), now());
        $gross = (int) round($price * 100);
        $this->assertSame(intdiv($gross * 1000 + 5000, 10000), $estimate['commissionMinor']);
        $this->assertSame($gross, $overview['currencies']['ZMW']['services']['local']['net']);
        $this->assertSame(1000, $overview['operators']['agent']['purchase']);
        $this->assertSame(500, $overview['fees']);
        $this->assertSame(($direct ? 0 : 250) + $estimate['commissionMinor'], $overview['commissions']);
        $this->assertSame($gross + 500 - $overview['commissions'], $overview['contribution']);
        $this->assertSame(0, $overview['missingReceipts']);
        $this->assertSame(0, $driverLedger['issues']);
        $this->assertDatabaseCount('operator_work_terms', $direct ? 1 : 2);
        $this->assertDatabaseCount('operator_entries', $direct ? 3 : 4);
        $this->assertSame($direct ? 1 : 2, DB::table('operator_entries')->where('kind', 'commission_pending')->count());
        $this->actingAs($this->admin)->get($screen)->assertOk()->assertSee('Delivered')->assertSee('Accepted terms')->assertDontSee('Send mobile offer');
    }

    public function test_dispatch_protects_active_driver_and_rechecks_after_expiry(): void
    {
        $service = app(ShipmentDispatchService::class);
        $other = Driver::create(['name'=>'Other driver','email'=>'second@example.test','user_id'=>$this->admin->id,
            'code'=>903,'branch_id'=>$this->shipment->branch_id]);
        try {
            $service->send($this->admin,$this->shipment->id,$other->id);
            $this->fail('A mobile assignment must not lose its driver.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('driver_id',$e->errors());
        }
        $this->assertNotEquals($other->id,$this->shipment->fresh()->captain_id);
        $this->travel(31)->minutes();
        $service->send($this->admin,$this->shipment->id,$other->id);
        $this->assertEquals($other->id,$this->shipment->fresh()->captain_id);
    }

    private function acceptedJob(bool $funded = false): void
    {
        $this->withHeader('X-CSRF-Token', $this->csrf)->withSession(['_token' => $this->csrf]);
        session()->save();
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        if ($funded) $this->fund($this->terms('agent', ['mode'=>'fixed', 'fee'=>500, 'commission'=>250]), 600);
        $this->ready('agent');
        $this->ready('driver');
        $quote = $this->send('agent', 'GET', 'assignments')->assertOk()->json('data.items.0.floatQuote');
        $this->send('agent', 'POST', "assignments/{$this->id}/actions",
            ['revision'=>1, 'action'=>'accept', 'float'=>$quote ?? []])->assertOk();
        $this->action('driver', 'accept', 2)->assertOk();
    }

    private function chatInput(string $action = 'message', string $body = 'Waiting at reception'): array
    {
        return ['requestId'=>(string) \Illuminate\Support\Str::uuid()] + compact('action','body');
    }

    public function test_booking_pin_is_scoped_to_the_active_driver_stop(): void
    {
        $this->acceptedJob();
        $this->action('agent', 'collect', 3)->assertOk();
        $this->action('agent', 'release', 4)->assertOk();
        $this->action('driver', 'receive', 5)->assertOk();
        $id = $this->shipment->id;
        $client = $this->shipment->client_id;
        DB::table('shipments')->where('id', $id)->update(['booking_source'=>'online_booking', 'order_id'=>'OBR001']);
        $form = ['destination'=>'Destination', 'destinationLatitude'=>-15.4167, 'destinationLongitude'=>28.2833];
        $payload = json_encode(['service'=>'local', 'form'=>$form]);
        $booking = DB::table('online_booking_requests')->insertGetId([
            'shipment_id'=>$id, 'client_id'=>$client, 'branch_id'=>$this->shipment->branch_id,
            'reference'=>'OBR001', 'status'=>'accepted', 'service'=>'local', 'payload'=>$payload,
            'pickup_address'=>'Origin', 'destination_address'=>'Destination', 'recipient_name'=>'Demo', 'recipient_phone'=>'000',
        ]);
        DB::table('customer_portal_shipment_drafts')->insert([
            'client_id'=>$client, 'online_booking_id'=>$booking, 'shipment_id'=>$id, 'status'=>'submitted', 'payload'=>$payload,
        ]);
        $this->send('driver', 'GET', 'assignments')->assertOk()->assertJsonMissing(['latitude'=>-15.4167]);
        $this->send('driver', 'POST', 'current-stop/start', ['assignmentId'=>$this->id, 'revision'=>6])
            ->assertOk()->assertJsonPath('data.currentStop.bookingPin', ['shipmentId'=>$id, 'latitude'=>-15.4167, 'longitude'=>28.2833]);
        $this->send('agent', 'GET', 'current-stop')->assertOk()->assertJsonMissing(['latitude'=>-15.4167]);
        DB::table('online_booking_requests')->where('id', $booking)->update(['destination_address'=>'Changed address']);
        $this->assertArrayNotHasKey('bookingPin', $this->send('driver', 'GET', 'current-stop')->assertOk()->json('data.currentStop'));
        $form['destinationLatitude'] = 70;
        DB::table('online_booking_requests')->where('id', $booking)->update([
            'destination_address'=>'Destination', 'payload'=>json_encode(['service'=>'local', 'form'=>$form]),
        ]);
        $this->assertArrayNotHasKey('bookingPin', $this->send('driver', 'GET', 'current-stop')->assertOk()->json('data.currentStop'));
        $this->action('driver', 'present', 6)->assertStatus(409); // fabricated booking has no valid bill
        DB::table('customer_portal_shipment_drafts')->where('online_booking_id', $booking)->delete();
        DB::table('online_booking_requests')->where('id', $booking)->delete();
        DB::table('shipments')->where('id', $id)->update(['booking_source'=>$this->shipment->booking_source]);
        $this->action('driver', 'present', 6)->assertOk();
        $this->send('driver', 'GET', 'current-stop')->assertJsonPath('data.currentStop', null);
    }

    public function test_mobile_conversation_adapter_replay(): void
    {
        $this->acceptedJob();
        $path = "conversations/$this->id";
        $roles = ['customer', 'agent', 'driver'];
        foreach ($roles as $role) {
            $this->send($role, 'POST', $path, $this->chatInput())->assertOk();
        }
        $fixtures = [];
        foreach ($roles as $role) {
            $inbox = $this->send($role, 'GET', 'conversations')->assertOk()
                ->assertJsonPath('data.items.0.unreadCount', 2)->json('data');
            $history = $this->send($role, 'GET', "$path?after=0")->assertOk()
                ->assertJsonCount(3, 'data.messages')->json('data');
            $receipts = collect($history['messages'])->where('unread', true)->pluck('receipt')->all();
            $read = $this->send($role, 'POST', "$path/read", compact('receipts'))->assertOk()->json('data');
            $replay = $this->send($role, 'GET', "$path?after=0")->assertOk()->json('data');
            $this->assertSame([false, false, false], array_column($replay['messages'], 'unread'));
            $fixtures[$role] = compact('inbox', 'history', 'read', 'replay');
        }
        if ($file = getenv('NWC_MOBILE_FIXTURES')) {
            file_put_contents($file.'.conversations', json_encode($fixtures, JSON_THROW_ON_ERROR));
        }
    }

    public function test_conversation_read_is_selective_idempotent_and_private(): void
    {
        $this->acceptedJob();
        $path = "conversations/$this->id";
        $send = fn ($role) => $this->send($role, 'POST', $path, $this->chatInput())->assertOk()->json('data.receipt');
        $read = fn ($role, $receipts) => $this->send($role, 'POST', "$path/read", compact('receipts'));
        $count = fn ($role) => $this->send($role, 'GET', 'conversations')->assertOk()->json('data.items.0.unreadCount');
        $first = $send('agent');
        $this->send('customer', 'GET', $path)->assertJsonPath('data.messages.0.unread', true);
        $second = $send('driver');
        $this->assertSame(2, $count('customer'));
        $this->assertSame(1, $count('agent'));
        $this->withHeader('X-CSRF-Token','invalid');
        $read('customer', [$first])->assertStatus(419);
        $this->withHeader('X-CSRF-Token', $this->csrf);
        $read('customer', [])->assertUnprocessable();
        $read('customer', [$first, $first])->assertUnprocessable();
        $read('customer', [$first, (string) \Illuminate\Support\Str::uuid()])->assertNotFound();
        $read('agent', [$first])->assertNotFound();
        $this->assertDatabaseCount('mobile_message_reads', 0);
        $read('customer', [$first])->assertOk()->assertJsonPath('data.receipts', [$first]);
        $time = DB::table('mobile_message_reads')->value('read_at');
        $this->travel(2)->seconds();
        $read('customer', [$first])->assertOk();
        $this->assertEquals($time, DB::table('mobile_message_reads')->value('read_at'));
        $session = $this->postJson('/api/v1/auth/login', ['identifier'=>$this->customer->email,
            'password'=>'fixture'])->assertOk()->json('meta.mobileSession');
        $this->tokens['customer'] = $session['token'];
        $this->withHeader('X-CSRF-Token', $session['csrfToken']);
        $this->assertSame(1, $count('customer'));
        $this->assertSame(1, $count('driver'));
        $this->send('customer', 'GET', $path)->assertJsonPath('data.messages.0.unread', false)
            ->assertJsonPath('data.messages.1.unread', true);
        $this->send('driver', 'GET', $path)->assertJsonPath('data.messages.0.readAt', null)
            ->assertJsonPath('data.messages.0.unread', true)->assertJsonPath('data.messages.1.unread', false);
        $read('customer', [$second,$first])->assertOk()->assertJsonPath('data.receipts', [$first,$second]);
        $read('agent', [$second])->assertOk();
        $read('driver', [$first])->assertOk();
        $this->assertSame(0, $count('customer'));
        $this->assertDatabaseCount('mobile_message_reads', 4);
        $this->assertDatabaseCount('mobile_messages', 2);
        $this->assertDatabaseCount('mobile_dispatch_events', 3);
        $this->assertDatabaseCount('operator_entries', 0);
    }

    public function test_conversation_scope_replay_and_privacy(): void
    {
        $path = "conversations/$this->id";
        $this->send('agent', 'GET', $path)->assertNotFound();
        $this->acceptedJob();
        $this->send('customer', 'GET', 'conversations')->assertOk()->assertJsonPath('data.items.0.assignmentId', $this->id);
        $input = $this->chatInput();
        $this->withHeader('X-CSRF-Token', 'invalid')->send('customer', 'POST', $path, $input)->assertStatus(419);
        $this->withHeader('X-CSRF-Token', $this->csrf);
        $receipt = $this->send('customer', 'POST', $path, $input)->assertOk()->json('data.receipt');
        $this->send('customer', 'POST', $path, $input)->assertOk()->assertJsonPath('data.receipt', $receipt);
        $this->send('customer', 'POST', $path, ['body'=>'Different text'] + $input)->assertStatus(409);
        $this->send('driver', 'POST', $path, $this->chatInput('message','Call 123456789'))->assertStatus(422);
        $this->send('driver', 'POST', $path, $this->chatInput('resolve'))->assertUnprocessable();
        $this->send('agent', 'GET', 'conversations/999999')->assertNotFound();
        $this->withToken($this->tokens['agent'])->getJson("/api/v1/mobile/driver/$path")->assertUnauthorized();
        foreach (['customer','agent','driver'] as $role) {
            $result = $this->send($role, 'GET', $path)->assertOk()->assertJsonCount(1, 'data.messages')
                ->assertJsonPath('data.messages.0.body', $input['body'])->assertJsonPath('data.messages.0.actor', 'customer')
                ->assertDontSee('user_id')->assertDontSee($this->customer->email);
            $this->send($role, 'GET', $path.'?after='.$result->json('data.nextAfter'))->assertJsonCount(0, 'data.messages');
        }
        $this->assertDatabaseCount('mobile_messages', 1);
        $this->assertNotSame($input['body'], DB::table('mobile_messages')->value('body'));
        $this->assertDatabaseCount('mobile_dispatch_events', 3);
        $this->assertDatabaseCount('operator_entries', 0);
        $access = app(MobileAccess::class);
        $access->decide($this->admin, $this->agent->id, 'agent', ['action'=>'revoke',
            'reason'=>'Removed', 'version'=>$access->latest($this->agent->id,'agent')->id]);
        $this->send('agent', 'GET', $path)->assertForbidden();
    }

    public function test_conversation_support_owner_deadline_and_receipt_do_not_move_custody(): void
    {
        $this->acceptedJob();
        $path = "conversations/$this->id";
        $input = $this->chatInput('escalate','Please check the pickup instructions');
        $this->send('driver', 'POST', $path, $input)->assertOk();
        $this->send('driver', 'POST', $path, $input)->assertOk();
        $this->send('customer', 'POST', $path, $this->chatInput('escalate'))->assertStatus(409);
        $review = $this->send('agent','GET',$path)->assertJsonPath('data.support.overdue',false)->json('data.support.id');
        $store = route('shipments.dispatch.store', $this->shipment->id);
        $screen = route('shipments.dispatch.index', ['mobile'=>$this->shipment->id]);
        $data = ['mobile_action'=>'conversation', 'assignment'=>$this->id, 'reviewId'=>$review];
        $claim = $data + $this->chatInput('claim','');
        $this->actingAs($this->driver)->postJson($store, $claim)->assertForbidden();
        $this->actingAs($this->admin)->get($screen)->assertOk()->assertSee('Claim request')->assertSee($input['body']);
        $this->get(route('shipments.dispatch.index',['assignment'=>'support']))->assertOk()->assertSee('BOX-1');
        $overdue = route('shipments.dispatch.index',['assignment'=>'overdue']);
        $this->get($overdue)->assertOk()->assertDontSee('BOX-1');
        DB::table('mobile_support_reviews')->update(['review_by'=>now()->subMinute()]);
        $this->get($overdue)->assertOk()->assertSee('BOX-1')->assertSee('1 overdue request')->assertSee('Unclaimed');
        $resolve = $data + $this->chatInput('resolve','Pickup details verified');
        $this->postJson($store, $resolve)->assertForbidden();
        $this->postJson($store, $claim)->assertRedirect();
        $this->get($overdue)->assertOk()->assertSee('Yours');
        $this->postJson($store, $data + $this->chatInput('message', 'Checking instructions'))->assertRedirect();
        $this->postJson($store, $resolve)->assertRedirect();
        $this->postJson($store, $resolve)->assertRedirect();
        $this->get($overdue)->assertOk()->assertDontSee('BOX-1');
        $chat = $this->send('customer','GET',$path)->assertOk()->assertJsonCount(4,'data.messages')
            ->assertJsonPath('data.support.status','resolved')->json('data');
        $this->assertSame($chat['messages'][3]['receipt'], $chat['support']['closureReceipt']);
        $this->assertDatabaseCount('mobile_delivery_incidents', 0);
        $this->assertDatabaseHas('mobile_assignments',['id'=>$this->id, 'state'=>'assigned','revision'=>3]);
    }

    public function test_conversation_pages_and_other_customer_are_isolated(): void
    {
        $this->acceptedJob();
        $path = "conversations/$this->id";
        $this->send('customer', 'POST', $path, $this->chatInput())->assertOk();
        $row = (array) DB::table('mobile_messages')->sole();
        unset($row['id']);
        for ($i=0; $i<50; $i++) {
            DB::table('mobile_messages')->insert(['receipt'=>(string) \Illuminate\Support\Str::uuid(),
                'request_id'=>(string) \Illuminate\Support\Str::uuid()] + $row);
        }
        $first = $this->send('driver','GET',$path)->assertJsonCount(50,'data.messages')
            ->assertJsonPath('data.hasMore',true)->json('data.nextAfter');
        $last = $this->send('driver','GET',"$path?after=$first")->assertJsonCount(1,'data.messages')
            ->assertJsonPath('data.hasMore',false)->json('data.nextAfter');
        $this->assertGreaterThan($first, $last);
        $this->send('driver','GET','conversations')->assertJsonPath('data.items.0.lastMessageId', $last);
        $owner = User::create(['role'=>4,'verified'=>true,'name'=>'Other',
            'email'=>'other@example.test','password'=>bcrypt('fixture')]);
        config(['mobile_staging.otp_users'=>config('mobile_staging.otp_users') + [$owner->id=>$owner->email]]);
        Client::create(['name'=>'Other','email'=>$owner->email,'user_id'=>$owner->id,'code'=>872,
            'responsible_mobile'=>'+260970000002','is_archived'=>0]);
        $other = $this->postJson('/api/v1/auth/login', ['identifier'=>$owner->email,
            'password'=>'fixture'])->assertOk()->json('meta.mobileSession');
        $this->tokens['customer'] = $other['token'];
        $this->withHeader('X-CSRF-Token', $other['csrfToken']);
        $this->send('customer','GET','conversations')->assertJsonCount(0, 'data.items');
        $this->send('customer','GET',$path)->assertNotFound();
        $this->send('customer','POST',$path,$this->chatInput())->assertNotFound();
        $this->send('customer','POST',"$path/read",['receipts'=>[DB::table('mobile_messages')->value('receipt')]])
            ->assertNotFound();
        $this->assertDatabaseCount('mobile_message_reads', 0);
    }

    public function test_conversation_replacement_has_separate_history_and_old_writes_are_blocked(): void
    {
        $this->acceptedJob();
        $old = "conversations/$this->id";
        $receipt = $this->send('agent', 'POST', $old, $this->chatInput())->assertOk()->json('data.receipt');
        $this->reportIssue('agent','reassignment',3)->assertOk();
        $this->decideIssue('reassign',4)->assertRedirect();
        $this->send('agent','POST',$old,$this->chatInput())->assertStatus(409);
        $this->id = $this->offer();
        $this->action('agent','accept',1)->assertOk();
        $this->action('driver','accept',2)->assertOk();
        $this->send('customer','GET',"conversations/$this->id")->assertOk()->assertJsonCount(0,'data.messages');
        $this->send('driver','POST',"conversations/$this->id/read",['receipts'=>[$receipt]])->assertNotFound();
        $this->send('driver','POST',"$old/read",['receipts'=>[$receipt]])->assertOk();
        $this->send('driver','GET',$old)->assertJsonPath('data.messages.0.unread',false)->assertOk()->assertJsonCount(1,'data.messages')->assertJsonPath('data.canSend',false);
    }

    private function reportIssue(string $role, string $issue, int $revision)
    {
        return $this->send($role, 'POST', "assignments/{$this->id}/incidents",
            ['action' => 'report'] + compact('issue', 'revision'));
    }

    private function decideIssue(string $decision, int $revision, ?string $reference = null)
    {
        return $this->actingAs($this->admin)->postJson(route('shipments.dispatch.store', $this->shipment->id),
            ['mobile_action' => 'incident', 'assignment' => $this->id, 'note' => 'Verified by dispatch']
                + compact('decision', 'revision') + ($reference ? compact('reference') : []));
    }

    public function test_incident_ends_location_access_and_a_revoked_session_cannot_report(): void
    {
        $path = $this->pickup();
        $this->reportIssue('agent', 'pickup_failed', 3)->assertOk();
        $this->send('customer', 'GET', 'dashboard')->assertJsonPath('data.locationAssignments', []);
        $this->send('customer', 'POST', "$path/request")->assertNotFound();
        $this->send('agent', 'POST', 'current-stop/start', ['assignmentId'=>$this->id, 'revision'=>4])->assertStatus(409);
        $access = app(MobileAccess::class);
        $access->decide($this->admin, $this->agent->id, 'agent', ['action'=>'revoke',
            'reason'=>'Removed', 'version'=>$access->latest($this->agent->id, 'agent')->id]);
        $this->reportIssue('agent', 'pickup_failed', 3)->assertForbidden();
    }

    public function test_support_inbox_is_admin_only_and_posts_replies(): void
    {
        $case = \Modules\Cargo\Entities\Support::create(['user_id'=>$this->customer->id,'subject'=>'Status','category'=>'general','message'=>'Check it','status'=>'open','priority'=>'normal']);
        $path = route('cargo.support.reply', $case->id);
        $this->withSession(['_token'=>'inbox-test']);
        $body = ['lastMessageId'=>'0','body'=>'Reply from admin', '_token'=>'inbox-test'];
        $this->actingAs($this->customer,'web')->post($path,$body)->assertForbidden();
        $this->get(route('cargo.support.inbox'))->assertForbidden();
        $this->actingAs($this->admin,'web')->post($path,$body)->assertRedirect(route('cargo.support.inbox',$case->id));
        $this->assertDatabaseHas('support_case_messages',['support_id'=>$case->id,'body'=>$body['body'],'from_support'=>true]);
        $this->get(route('cargo.support.inbox',$case->id))->assertOk()->assertSee('Reply from admin');
    }

    public function test_customer_support_replies_are_private_ordered_and_guarded_against_replay(): void
    {
        $this->withToken($this->tokens['customer'])->withHeader('X-CSRF-Token', $this->csrf);
        $url = '/api/v1/support/cases';
        $id = $this->postJson($url, ['category'=>'customer-support','subject'=>'Order status','detail'=>'Pickup time?'])->assertCreated()->json('data.id');
        $path = "$url/$id";
        $this->getJson($path)->assertOk()->assertJsonPath('data.messages', [])->assertJsonPath('data.canReply', true);
        $body = ['lastMessageId'=>0, 'body'=>'Please check today'];
        $first = $this->postJson("$path/messages", $body)->assertOk()->assertJsonPath('data.messages.0.sender','customer')->json('data.messages.0.id');
        $this->postJson("$path/messages",$body)->assertStatus(409);
        $this->postJson("$path/messages",['body'=>' ','lastMessageId'=>$first])->assertStatus(422);
        $foreign = \Modules\Cargo\Entities\Support::create(['user_id'=>$this->driver->id,'subject'=>'Private','category'=>'general','message'=>'Private','status'=>'open','priority'=>'normal']);
        $this->getJson("$url/$foreign->id")->assertNotFound();
        $this->postJson("$url/$foreign->id/messages",$body)->assertNotFound();
        app(\Modules\Cargo\Services\SupportThread::class)->append($this->admin,$id,true,'Checking now',$first);
        $second = $this->getJson($path)->assertOk()->assertJsonPath('data.messages.1.sender','support')
            ->assertJsonPath('data.messages.1.body','Checking now')->json('data.messages.1.id');
        \Modules\Cargo\Entities\Support::whereKey($id)->update(['status'=>'resolved']);
        $this->postJson("$path/messages",['body'=>'Customer follow-up','lastMessageId'=>$second])->assertStatus(409);
        $this->assertDatabaseCount('support_case_messages',2);
    }

    public function test_incident_customer_support_checks_ownership_and_reuses_identical_active_cases(): void
    {
        $this->withToken($this->tokens['customer'])->withHeader('X-CSRF-Token', $this->csrf);
        $url = '/api/v1/support/cases';
        $body = ['category'=>'local-delivery','subject'=>'Damaged · BOX-1','detail'=>'Outer packaging damaged'];
        $this->postJson($url, $body)->assertStatus(422);
        $this->postJson($url, $body + ['shipmentNumber'=>'UNKNOWN'])->assertNotFound();
        $body['shipmentNumber'] = 'BOX-1';
        $id = $this->postJson($url, $body)->assertCreated()->assertJsonPath('data.shipmentNumber', 'BOX-1')->json('data.id');
        $this->getJson($url)->assertOk()->assertJsonFragment(['shipmentNumber'=>'BOX-1']);
        $this->postJson($url, $body)->assertOk()->assertJsonPath('data.id', $id);
        $this->assertDatabaseCount('supports', 1);
        $this->postJson($url, ['category'=>'general','subject'=>'Help','detail'=>'General question'])->assertCreated();
        $this->assertDatabaseCount('mobile_delivery_incidents', 0);
    }

    public function test_incident_customer_pickup_return_and_shipment_cancellation_boundaries(): void
    {
        $this->withToken($this->tokens['customer'])->withHeader('X-CSRF-Token', $this->csrf);
        $s = $this->shipment;
        $pickup = $this->postJson('/api/v1/pickups', ['shipmentId'=>$s->id, 'collectionPoint'=>'Reception'])
            ->assertCreated()->json('data.id');
        $url = "/api/v1/pickups/$pickup/cancel";
        $this->withHeader('If-Match', '2')->postJson($url)->assertStatus(409);
        $this->withHeader('If-Match', '1')->postJson($url)->assertOk()->assertJsonPath('data.revision', 2);
        $this->postJson($url)->assertStatus(409);
        $this->assertEquals(Shipment::APPROVED_STATUS, $s->fresh()->status_id);
        $this->action('agent', 'decline', 1)->assertOk();
        $this->withToken($this->tokens['customer']);
        $s->status_id = Shipment::SAVED_STATUS;
        $s->paid = 1;
        $s->revision = 1;
        $s->saveOrFail();
        $cancel = fn () => $this->postJson("/api/v1/shipments/{$s->id}/actions", ['action'=>'cancel']);
        $cancel()->assertStatus(409);
        $s->paid = 0;
        $s->saveOrFail();
        $cancel()->assertOk()->assertJsonPath('data.status','cancelled')->assertJsonPath('data.revision', 2);
        $cancel()->assertStatus(409);
        $body = ['shipmentId'=>$s->id, 'reason'=>'Broken', 'handover'=>'drop_off'];
        $this->postJson('/api/v1/returns', $body)->assertStatus(422);
        $s->refresh()->update(['status_id'=>Shipment::DELIVERED_STATUS]);
        $id = $this->postJson('/api/v1/returns', $body)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/returns', $body)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson("/api/v1/returns/$id/cancel")->assertOk()->assertJsonPath('data.revision', 2);
        $this->postJson("/api/v1/returns/$id/cancel")->assertStatus(409);
        $this->assertEquals(Shipment::DELIVERED_STATUS, $s->fresh()->status_id);
    }

    public function test_incident_review_projection_hides_staff_and_preserves_return_permissions(): void
    {
        $this->acceptedJob();
        $manifest = fn ($role) => $this->send($role, 'GET', 'assignments')->assertOk()->json('data.items.0');
        $this->assertArrayHasKey('incidentReview', $manifest('agent'));
        $this->assertNull($manifest('agent')['incidentReview']);
        $this->action('agent', 'collect', 3)->assertOk();
        $this->reportIssue('agent', 'damaged', 4)->assertOk();
        $case = DB::table('mobile_delivery_incidents')->first();
        $expected = ['id'=>$case->id, 'reviewBy'=>\Illuminate\Support\Carbon::parse($case->review_by)->utc()->toIso8601String(),
            'overdue'=>false, 'claimed'=>false];
        $this->assertSame($expected, $manifest('driver')['incidentReview']);
        $store = route('shipments.dispatch.store', $this->shipment->id);
        $input = ['mobile_action'=>'ownership', 'assignment'=>$this->id, 'revision'=>5, 'incident'=>$case->id];
        $this->actingAs($this->admin)->postJson($store, $input + ['operation'=>'claim', 'version'=>0,
            'note'=>'Internal review only'])->assertRedirect();
        $expected['claimed'] = true;
        $this->assertSame($expected, $manifest('agent')['incidentReview']);
        $this->decideIssue('authorize_return', 5)->assertRedirect();
        $past = now()->subMinute()->startOfSecond();
        DB::table('mobile_delivery_incidents')->update(['review_by'=>$past]);
        $expected['overdue'] = true;
        $expected['reviewBy'] = $past->utc()->toIso8601String();
        foreach (['agent','driver'] as $role) {
            $item = $manifest($role);
            $this->assertSame($expected, $item['incidentReview']);
            $this->assertSame('return_authorized', $item['incidentStatus']);
            $this->assertSame($role === 'agent', $item['canTenderReturn']);
            $this->assertSame([], $item['actions']);
            $this->assertStringNotContainsString('Internal review only', json_encode($item));
            $this->assertStringNotContainsString('Verified by dispatch', json_encode($item));
            $this->assertArrayNotHasKey('incident_owner', $item);
            if ($file = getenv('NWC_MOBILE_FIXTURES')) {
                file_put_contents($file.'.incident.'.$role, json_encode($item, JSON_THROW_ON_ERROR));
            }
        }
        $this->send('agent', 'POST', "assignments/{$this->id}/scan", ['reference'=>'BOX-1'])
            ->assertOk()->assertJsonPath('data.incidentReview', $expected);
        $this->actingAs($this->admin)->postJson($store, array_replace($input, [
            'revision'=>6, 'operation'=>'release', 'version'=>DB::table('mobile_incident_ownership')->max('id'),
            'note'=>'Shift change']))->assertRedirect();
        $expected['claimed'] = false;
        $this->assertSame($expected, $manifest('agent')['incidentReview']);
    }

    public function test_incident_review_enforces_branch_and_excludes_assignment_participants(): void
    {
        $this->acceptedJob();
        $this->reportIssue('agent', 'pickup_failed', 3)->assertOk();
        DB::table('mobile_delivery_incidents')->update(['review_by'=>now()->subMinute()]);
        $queue = route('shipments.dispatch.index', ['assignment'=>'late_incidents']);
        $store = route('shipments.dispatch.store', $this->shipment->id);
        $claim = ['mobile_action'=>'ownership', 'assignment'=>$this->id, 'revision'=>4,
            'incident'=>DB::table('mobile_delivery_incidents')->value('id'), 'operation'=>'claim', 'version'=>0];
        $group = DB::table('permission_groups')->insertGetId(['name'=>'review-test']);
        \Spatie\Permission\Models\Permission::firstOrCreate(['name'=>'manage-dispatch', 'guard_name'=>'web'],
            ['permission_group_id'=>$group]);
        $staff = User::create(['role'=>User::STAFF, 'verified'=>true, 'name'=>'Other branch',
            'email'=>'other-branch@example.test', 'password'=>bcrypt('fixture')]);
        \Modules\Cargo\Entities\Staff::create(['code'=>999, 'user_id'=>$staff->id, 'branch_id'=>9999, 'responsible_mobile'=>'000']);
        $staff->givePermissionTo('manage-dispatch');
        $this->actingAs($staff)->get($queue)->assertOk()->assertDontSee('BOX-1')->assertDontSee('1 overdue incident');
        $this->postJson($store, $claim)->assertForbidden();
        foreach ([$this->customer, $this->agent, $this->driver] as $participant) {
            $participant->role = User::ADMIN;
            $this->actingAs($participant)->postJson($store, $claim)->assertForbidden();
        }
        $this->assertDatabaseCount('mobile_incident_ownership', 0);
    }

    public function test_incident_review_ownership_is_versioned_and_keeps_custody_and_deadline(): void
    {
        $this->acceptedJob();
        $this->reportIssue('agent', 'pickup_failed', 3)->assertOk();
        $queue = route('shipments.dispatch.index', ['assignment'=>'late_incidents']);
        $screen = route('shipments.dispatch.index', ['mobile'=>$this->shipment->id]);
        $store = route('shipments.dispatch.store', $this->shipment->id);
        $this->actingAs($this->admin)->get($queue)->assertOk()->assertDontSee('BOX-1');
        DB::table('mobile_delivery_incidents')->update(['review_by'=>now()->subMinute()]);
        $case = DB::table('mobile_delivery_incidents')->first();
        $this->get($queue)->assertOk()->assertSee('BOX-1')->assertSee('1 overdue incident')->assertSee('Unclaimed');
        $this->get($screen)->assertOk()->assertSee('Claim review');
        $base = ['mobile_action'=>'ownership', 'assignment'=>$this->id, 'revision'=>4, 'incident'=>$case->id];
        $claim = $base + ['operation'=>'claim', 'version'=>0];
        $other = User::create(['role'=>1, 'verified'=>true, 'name'=>'Second manager',
            'email'=>'second@example.test', 'password'=>bcrypt('fixture')]);
        $this->actingAs($this->driver)->postJson($store, $claim)->assertForbidden();
        $this->actingAs($this->admin)->postJson($store, $claim)->assertRedirect();
        $this->get($queue)->assertOk()->assertSee('Yours');
        $this->get($screen)->assertOk()->assertSee('Release review');
        $version = DB::table('mobile_incident_ownership')->max('id');
        $this->actingAs($other)->postJson($store, $claim)->assertStatus(409);
        $this->get($screen)->assertOk()->assertSee('Take over review')->assertDontSee('Record decision');
        $this->postJson($store, ['mobile_action'=>'incident', 'assignment'=>$this->id, 'revision'=>4,
            'decision'=>'reassign', 'note'=>'Stale review'])->assertStatus(409);
        $takeover = $base + ['operation'=>'takeover', 'version'=>$version];
        $this->postJson($store, $takeover)->assertUnprocessable();
        $this->postJson($store, $takeover + ['note'=>'Shift change'])->assertRedirect();
        $this->get($screen)->assertOk()->assertSee('Shift change')->assertSee('Record decision');
        $this->decideIssue('reassign', 4)->assertStatus(409);
        $release = $base + ['operation'=>'release', 'note'=>'End of shift'];
        $this->actingAs($other)->postJson($store, $release + ['version'=>$version])->assertStatus(409);
        $this->postJson($store, $release + ['version'=>DB::table('mobile_incident_ownership')->max('id')])->assertRedirect();
        $this->get($queue)->assertOk()->assertSee('Unclaimed');
        $this->assertDatabaseCount('mobile_incident_ownership', 3);
        $this->assertDatabaseHas('mobile_assignments', ['id'=>$this->id, 'revision'=>4, 'state'=>'assigned']);
        $this->assertDatabaseHas('mobile_delivery_incidents', ['id'=>$case->id, 'review_by'=>$case->review_by, 'status'=>'review']);
        $this->assertDatabaseMissing('mobile_dispatch_events', ['assignment_id'=>$this->id, 'revision'=>5]);
        $this->decideIssue('reassign', 4)->assertRedirect();
        $this->get($queue)->assertOk()->assertDontSee('BOX-1')->assertDontSee('1 overdue incident');
        $this->postJson($store, $claim)->assertStatus(409);
    }

    public function test_incident_reassignment_requires_staff_and_a_fresh_offer(): void
    {
        $this->acceptedJob();
        $this->reportIssue('driver', 'pickup_failed', 3)->assertStatus(409);
        $this->reportIssue('agent', 'pickup_failed', 2)->assertStatus(409);
        $receipt = $this->reportIssue('agent', 'pickup_failed', 3)->assertOk()->json('data.receipt');
        $this->reportIssue('agent', 'pickup_failed', 3)->assertJsonPath('data.receipt', $receipt);
        $this->reportIssue('agent', 'reassignment', 3)->assertStatus(409);
        $this->withToken($this->tokens['customer'])->getJson('/api/v1/notifications')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.type', 'exception')->assertDontSee('pickup_failed');
        $this->action('agent', 'collect', 4)->assertStatus(409);
        $this->actingAs($this->driver)->postJson(route('shipments.dispatch.store', $this->shipment->id),
            ['mobile_action'=>'incident', 'assignment'=>$this->id, 'decision'=>'reassign',
                'revision'=>4, 'note'=>'Try another operator'])->assertForbidden();
        $this->actingAs($this->admin)->get(route('shipments.dispatch.index', ['mobile'=>$this->shipment->id]))
            ->assertOk()->assertSee('Pickup failed');
        $this->get(route('shipments.dispatch.index', ['assignment'=>'incidents']))->assertOk()->assertSee('On hold');
        $this->withToken($this->tokens['customer'])->patchJson("/api/v1/shipments/{$this->shipment->id}/delivery",
            ['recipientName'=>'Changed'])->assertStatus(409);
        $this->decideIssue('authorize_return', 4)->assertStatus(409);
        $this->decideIssue('reassign', 3)->assertStatus(409);
        $this->decideIssue('reassign', 4)->assertRedirect();
        $this->decideIssue('reassign', 4)->assertRedirect();
        $this->assertDatabaseCount('mobile_delivery_incidents', 1);
        $this->assertDatabaseHas('mobile_assignments', ['id'=>$this->id, 'state'=>'released', 'active_shipment'=>null]);
        $this->assertNotEquals($this->id, $this->offer());
        $this->action('agent', 'collect', 5)->assertStatus(409);
    }

    private function returnForCount(): void
    {
        $this->acceptedJob();
        $this->action('agent', 'collect', 3)->assertOk();
        $this->reportIssue('agent', 'return_to_branch', 4)->assertOk();
        $this->decideIssue('authorize_return', 5)->assertRedirect();
        $this->send('agent', 'POST', "assignments/{$this->id}/incidents",
            ['action'=>'tender', 'revision'=>6, 'reference'=>'BOX-1'])->assertOk();
        $this->countParcel($this->admin, 'open')->assertStatus(409);
        $this->decideIssue('receive_return', 7, 'BOX-1')->assertRedirect();
    }

    private function countParcel(User $user, string $operation, array $fields = [])
    {
        return $this->actingAs($user)->postJson(route('shipments.dispatch.store', $this->shipment->id),
            $fields + ['mobile_action'=>'branch_count', 'assignment'=>$this->id, 'operation'=>$operation,
                'version'=>DB::table('mobile_branch_counts')->max('id') ?? 0,
                'shift'=>in_array($operation, ['open','close']) ? 'Day' : 'Night',
                'rack'=>'A-01', 'counted'=>3, 'reference'=>'BOX-1']);
    }

    public function test_counted_custody_recovery_after_revocation_requires_independent_receipt(): void
    {
        $this->acceptedJob();
        DB::table('package_shipment')->insert(['shipment_id'=>$this->shipment->id,'package_id'=>1,'qty'=>3]);
        config(['mobile_operations.piece_checks'=>true]);
        $this->send('agent','GET','assignments')->assertJsonPath('data.items.0.pieceCountRequired',true);
        $this->action('agent','collect',3)->assertUnprocessable();
        $collect = fn ($count) => $this->send('agent','POST',"assignments/{$this->id}/actions",
            ['revision'=>3,'action'=>'collect','reference'=>'BOX-1','counted'=>$count]);
        $collect(2)->assertUnprocessable();
        $receipt = $collect(3)->assertOk()->json('data.receipt');
        $collect(3)->assertJsonPath('data.receipt',$receipt);
        $collect(2)->assertStatus(409);
        $access = app(MobileAccess::class);
        $access->decide($this->admin,$this->agent->id,'agent',['action'=>'revoke','reason'=>'Removed',
            'version'=>$access->latest($this->agent->id,'agent')->id]);
        $this->reportIssue('agent','missing',4)->assertForbidden();
        $staff = User::create(['role'=>1,'verified'=>true,'name'=>'Receiver','email'=>'receiver@example.test','password'=>bcrypt('fixture')]);
        $review = fn ($actor,$decision,$revision,$extra=[]) => $this->actingAs($actor)->postJson(
            route('shipments.dispatch.store',$this->shipment->id),
            $extra + ['mobile_action'=>'incident','assignment'=>$this->id,'decision'=>$decision,'revision'=>$revision,'note'=>'Physically verified at branch']);
        $review($this->admin,'staff_report',4)->assertRedirect();
        $review($this->admin,'authorize_return',5)->assertRedirect();
        $review($this->admin,'witness_tender',6,['reference'=>'BOX-1','counted'=>2])->assertUnprocessable();
        $review($this->admin,'witness_tender',6,['reference'=>'BOX-1','counted'=>3])->assertRedirect();
        $review($this->admin,'receive_return',7,['reference'=>'BOX-1','counted'=>3])->assertForbidden();
        $review($staff,'receive_return',7,['reference'=>'WRONG','counted'=>3])->assertUnprocessable();
        $review($staff,'receive_return',7,['reference'=>'BOX-1','counted'=>2])->assertRedirect();
        $this->assertDatabaseHas('mobile_dispatch_events',['assignment_id'=>$this->id,'action'=>'return_count_mismatch','expected_pieces'=>3,'counted_pieces'=>2]);
        $this->assertDatabaseHas('mobile_assignments',['id'=>$this->id,'state'=>'collected','revision'=>8,'active_shipment'=>$this->shipment->id]);
        $review($staff,'receive_return',7,['reference'=>'BOX-1','counted'=>3])->assertStatus(409);
        $review($staff,'receive_return',8,['reference'=>'BOX-1','counted'=>3])->assertRedirect();
        $this->assertDatabaseHas('mobile_assignments',['id'=>$this->id,'state'=>'returned','active_shipment'=>null]);
        $this->assertTrue(\Modules\Cargo\Services\Mobile\BranchCount::queue()->where('shipment_id',$this->shipment->id)->exists());
    }

    public function test_branch_count_handover_preserves_holder_and_requires_independent_signoff(): void
    {
        $this->returnForCount();
        $incoming = User::create(['role'=>1,'verified'=>true,'name'=>'Incoming','email'=>'in@example.test','password'=>bcrypt('fixture')]);
        $supervisor = User::create(['role'=>1,'verified'=>true,'name'=>'Supervisor','email'=>'sign@example.test','password'=>bcrypt('fixture')]);
        foreach ([1, 2] as $qty) DB::table('package_shipment')->insert(['shipment_id'=>$this->shipment->id,'package_id'=>1,'qty'=>$qty]);
        $screen = route('shipments.dispatch.index', ['mobile'=>$this->shipment->id]);
        $this->get($screen)->assertOk()->assertSee('Record opening count')->assertDontSee('Send mobile offer');
        $this->get(route('shipments.dispatch.index', ['assignment'=>'handovers']))->assertOk()->assertSee('BOX-1');
        $this->countParcel($incoming, 'open')->assertForbidden();
        $this->countParcel($this->driver, 'open')->assertForbidden();
        $this->countParcel($this->admin, 'open', ['reference'=>'OTHER'])->assertUnprocessable();
        $this->countParcel($this->admin, 'open')->assertRedirect();
        $this->countParcel($this->admin, 'open', ['version'=>0])->assertStatus(409);
        $this->countParcel($this->admin, 'close', ['counted'=>2])->assertUnprocessable();
        $this->countParcel($this->admin, 'close', ['counted'=>2,'note'=>'One missing'])->assertRedirect();
        $queue = route('shipments.dispatch.index', ['assignment'=>'handovers']);
        $this->get($queue)->assertOk()->assertSee('BOX-1')->assertSee('Count · Discrepancy');
        $this->get($screen)->assertOk()->assertSee('Discrepancy recorded')->assertDontSee('Send mobile offer');
        $this->countParcel($this->admin, 'close', ['note'=>'Found third piece'])->assertRedirect();
        $this->countParcel($this->admin, 'accept')->assertForbidden();
        $this->agent->role = User::ADMIN;
        $this->countParcel($this->agent, 'accept')->assertForbidden();
        $this->countParcel($incoming, 'accept', ['shift'=>'Day'])->assertUnprocessable();
        $this->countParcel($incoming, 'accept', ['rack'=>'A-02','note'=>'Wrong shelf'])->assertRedirect();
        $last = fn () => DB::table('mobile_branch_counts')->latest('id')->first();
        $this->assertSame('discrepancy', $last()->state);
        $this->assertEquals($this->admin->id, $last()->holder_id);
        $this->assertSame('A-01', $last()->rack);
        $this->assertSame('A-02', $last()->observed_rack);
        $this->countParcel($incoming, 'accept', ['note'=>'Checked correct rack'])->assertRedirect();
        $this->assertEquals($incoming->id, $last()->holder_id);
        $this->countParcel($incoming, 'sign')->assertForbidden();
        $this->countParcel($this->admin, 'sign')->assertForbidden();
        $this->countParcel($supervisor, 'sign')->assertUnprocessable();
        $this->get($screen)->assertOk()->assertSee('Sign off handover');
        $this->countParcel($supervisor, 'sign', ['note'=>'Verified all pieces'])->assertRedirect();
        $this->assertSame('signed', $last()->state);
        $this->get($queue)->assertOk()->assertDontSee('BOX-1');
        $this->assertDatabaseCount('mobile_branch_counts', 6);
        $this->assertDatabaseHas('mobile_assignments',['id'=>$this->id,'state'=>'returned','revision'=>8]);
        $this->assertNotEquals($this->id, $this->offer());
        $this->countParcel($incoming, 'close', ['shift'=>'Night'])->assertStatus(409);
    }

    public function test_branch_count_refuses_unknown_or_changed_quantities_and_pending_reissue(): void
    {
        $this->returnForCount();
        $this->countParcel($this->admin, 'open')->assertStatus(409);
        $lines = DB::table('package_shipment')->where('shipment_id',$this->shipment->id);
        $lines->insert(['shipment_id'=>$this->shipment->id,'package_id'=>1,'qty'=>1.5]);
        $this->countParcel($this->admin, 'open')->assertStatus(409);
        $lines->update(['qty'=>3]);
        $this->countParcel($this->admin, 'open')->assertRedirect();
        $lines->update(['qty'=>4]);
        $this->countParcel($this->admin, 'close')->assertStatus(409);
        $this->assertDatabaseCount('mobile_branch_counts', 1);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->expectExceptionMessage('BRANCH_COUNT_PENDING');
        $this->offer();
    }

    public function test_billing_mismatch_never_hides_active_custody_or_blocks_safe_return(): void
    {
        $this->acceptedJob(true);
        $this->action('agent', 'collect', 3)->assertOk();
        DB::table('shipments')->where('id', $this->shipment->id)->update(['amount_to_be_collected'=>25]);
        $this->send('agent', 'GET', 'assignments')->assertJsonPath('data.items.0.custodian', 'agent');
        $this->action('agent', 'release', 4)->assertStatus(409);
        $this->assertDatabaseHas('mobile_assignments', ['id'=>$this->id, 'state'=>'collected', 'revision'=>4]);
        $this->reportIssue('agent', 'handover_failed', 4)->assertOk();
        $this->decideIssue('resume', 5)->assertStatus(409);
        $this->decideIssue('authorize_return', 5)->assertRedirect();
        $this->send('agent', 'POST', "assignments/{$this->id}/incidents",
            ['action'=>'tender', 'revision'=>6, 'reference'=>'BOX-1'])->assertOk();
        $this->send('agent','GET','wallet')->assertJsonPath('data.reservedMinor',500);
        $this->decideIssue('receive_return', 7, 'BOX-1')->assertRedirect();
        $this->assertDatabaseHas('mobile_assignments', ['id'=>$this->id, 'state'=>'returned', 'active_shipment'=>null]);
        $this->send('agent','GET','wallet')->assertJsonPath('data.reservedMinor',0)
            ->assertJsonPath('data.pendingCommissionMinor',0);
        $this->assertDatabaseCount('operator_entries', 1);
    }

    public function test_incident_handover_keeps_agent_custody_until_two_scans(): void
    {
        $this->acceptedJob();
        $this->action('agent', 'collect', 3)->assertOk();
        $this->action('agent', 'release', 4)->assertOk();
        $this->reportIssue('driver', 'damaged', 5)->assertStatus(409);
        $this->reportIssue('driver', 'handover_failed', 5)->assertOk();
        $this->action('driver', 'receive', 6)->assertStatus(409);
        $this->send('agent', 'GET', 'assignments')->assertJsonPath('data.items.0.custodian', 'agent')
            ->assertJsonPath('data.items.0.actions', [])->assertJsonPath('data.items.0.incidentStatus', 'review');
        $this->decideIssue('reassign', 6)->assertStatus(409);
        $this->decideIssue('authorize_return', 6)->assertRedirect();
        $this->decideIssue('receive_return', 7, 'BOX-1')->assertStatus(409);
        $tender = fn ($role, $reference) => $this->send($role, 'POST', "assignments/{$this->id}/incidents",
            ['action'=>'tender', 'revision'=>7, 'reference'=>$reference]);
        $tender('driver', 'BOX-1')->assertStatus(409);
        $tender('agent', 'WRONG')->assertStatus(422);
        $receipt = $tender('agent', 'BOX-1')->assertOk()->json('data.receipt');
        $tender('agent', 'BOX-1')->assertJsonPath('data.receipt', $receipt);
        $this->decideIssue('receive_return', 8, 'WRONG')->assertStatus(422);
        $this->decideIssue('receive_return', 8, 'BOX-1')->assertRedirect();
        $this->decideIssue('receive_return', 8, 'BOX-1')->assertRedirect();
        $this->assertDatabaseHas('mobile_assignments', ['id'=>$this->id, 'state'=>'returned', 'active_shipment'=>null]);
        $this->assertEquals(Shipment::IN_STOCK_STATUS, $this->shipment->fresh()->status_id);
        $this->assertNotEquals($this->id, $this->offer());
    }

    public function test_incident_failed_delivery_releases_reservation_only_after_branch_receipt(): void
    {
        $this->acceptedJob(true);
        $this->action('agent', 'collect', 3)->assertOk();
        $this->action('agent', 'release', 4)->assertOk();
        $this->action('driver', 'receive', 5)->assertOk();
        $this->reportIssue('driver', 'delivery_failed', 6)->assertOk();
        $this->decideIssue('authorize_return', 7)->assertRedirect();
        $this->send('driver', 'GET', 'assignments')->assertJsonPath('data.items.0.canTenderReturn', true);
        $this->send('driver', 'POST', "assignments/{$this->id}/incidents",
            ['action'=>'tender', 'revision'=>8, 'reference'=>'BOX-1'])->assertOk();
        $this->send('agent', 'GET', 'wallet')->assertJsonPath('data.reservedMinor', 500);
        $this->decideIssue('receive_return', 9, 'BOX-1')->assertRedirect();
        $this->send('agent', 'GET', 'wallet')->assertJsonPath('data.reservedMinor', 0)
            ->assertJsonPath('data.availableMinor', 600)->assertJsonPath('data.pendingCommissionMinor', 0);
        $this->assertDatabaseCount('operator_entries', 1);
    }

    public function test_incident_dispute_requires_a_new_presentation(): void
    {
        $this->acceptedJob();
        $this->action('agent', 'collect', 3)->assertOk();
        $this->action('agent', 'release', 4)->assertOk();
        $this->action('driver', 'receive', 5)->assertOk();
        $this->action('driver', 'present', 6)->assertOk();
        $this->reportIssue('driver', 'disputed_delivery', 7)->assertOk();
        $this->send('customer', 'GET', 'dashboard')->assertJsonPath('data.awaitingConfirmation', []);
        $this->withHeader('X-CSRF-Token', $this->csrf);
        $this->send('customer', 'POST', "assignments/{$this->id}/confirm",
            ['received'=>true, 'revision'=>8])->assertStatus(409);
        $this->decideIssue('resume', 8)->assertRedirect();
        $this->action('driver', 'present', 9)->assertOk();
        $this->assertDatabaseMissing('mobile_dispatch_events', ['action'=>'confirm']);
        $this->send('customer', 'GET', 'dashboard')->assertJsonPath('data.awaitingConfirmation.0.revision', 10);
    }

    public function test_operator_read_receipts_are_scoped_atomic_and_replayable(): void
    {
        $this->acceptedJob();
        $activity = fn ($role) => $this->send($role, 'GET', 'activity')->assertOk()->json('data.events');
        $read = fn ($role, $receipts) => $this->send($role, 'POST', 'activity/read', compact('receipts'));
        [$offer, $accepted, $assigned] = $activity('agent');
        $read('agent', [])->assertUnprocessable();
        $read('agent', [$offer['receipt'], $offer['receipt']])->assertUnprocessable();
        $read('driver', [$offer['receipt']])->assertNotFound();
        $read('agent', [$offer['receipt'], $accepted['receipt']])->assertNotFound();
        $this->assertDatabaseCount('mobile_activity_reads', 0);
        $read('agent', [$offer['receipt']])->assertOk()->assertJsonPath('data.receipts.0', $offer['receipt']);
        $read('agent', [$offer['receipt']])->assertOk();
        $events = $activity('agent');
        $this->assertNotEmpty($events[0]['readAt']);
        $this->assertSame([false,false,true], array_column($events, 'notification'));
        $this->assertSame(array_column([$offer,$accepted,$assigned], 'receipt'), array_column($events, 'receipt'));
        $this->assertTrue($activity('driver')[0]['notification']);
        $this->assertDatabaseCount('mobile_activity_reads', 1);
        $this->assertDatabaseCount('mobile_dispatch_events', 3);
        $this->withToken($this->tokens['customer'])->postJson('/api/v1/mobile/agent/activity/read',
            ['receipts'=>[$offer['receipt']]])->assertUnauthorized();
    }

    public function test_customer_inbox_scopes_reads_and_writes_on_shared_logins(): void
    {
        $this->withToken($this->tokens['customer'])->withHeader('X-CSRF-Token', $this->csrf);
        $insert = function ($user, $type, $data) {
            $id = (string) \Illuminate\Support\Str::uuid();
            DB::table('notifications')->insert([
                'id'=>$id, 'type'=>$type, 'notifiable_id'=>$user->id, 'notifiable_type'=>$user->getMorphClass(),
                'data'=>json_encode($data), 'created_at'=>now(), 'updated_at'=>now(),
            ]);
            return $id;
        };
        $base = '/api/v1/notifications';
        $legacy = \App\Notifications\GlobalNotification::class;
        $data = ['shipment_id'=>$this->shipment->id, 'title'=>'For this customer'];
        $linked = ['message'=>['id'=>$this->shipment->id, 'code'=>$this->shipment->code]];
        $allowed = $insert($this->customer, $legacy, ['type'=>'new_shipment'] + $linked);
        $mobile = $insert($this->customer, 'MobileDelivery', $data);
        $blocked = [
            $insert($this->customer, $legacy, ['type'=>'new_staff'] + $linked),
            $insert($this->customer, 'MobileDelivery', ['shipment_id'=>999999]),
            $insert($this->admin, 'MobileDelivery', $data),
            $insert($this->customer, $legacy, ['type'=>'new_shipment', 'message'=>['id'=>$this->shipment->id,'code'=>'OTHER']]),
        ];
        $list = $this->getJson($base)->assertOk()->assertJsonCount(2, 'data')->json('data');
        $this->assertEqualsCanonicalizing([$allowed, $mobile], array_column($list, 'id'));
        foreach ($blocked as $id) $this->patchJson("$base/$id/read")->assertNotFound();
        $this->withHeader('X-CSRF-Token', 'invalid')->postJson("$base/read-all")->assertStatus(419);
        $this->withHeader('X-CSRF-Token', $this->csrf)->patchJson("$base/$mobile/read")->assertOk()
            ->assertJsonPath('data.unread', false);
        $this->postJson("$base/read-all")->assertNoContent();
        $this->postJson("$base/read-all")->assertNoContent();
        $this->assertEqualsCanonicalizing($blocked, DB::table('notifications')->whereNull('read_at')->pluck('id')->all());
    }

    public function test_only_owner_can_rate_the_delivering_driver_after_confirmation(): void
    {
        $path = "assignments/{$this->id}/rating";
        $rate = fn ($stars) => $this->send('customer','POST',$path,compact('stars'));
        $rate(4)->assertStatus(419);
        $this->withHeader('X-CSRF-Token', $this->csrf);
        $rate(4)->assertNotFound();
        $this->acceptedJob();
        $this->action('agent','collect',3)->assertOk();
        $this->action('agent','release',4)->assertOk();
        $this->action('driver','receive',5)->assertOk();
        $this->action('driver','present',6)->assertOk();
        $rate(5)->assertNotFound();
        $this->send('customer','POST',"assignments/{$this->id}/confirm",['received'=>true,'revision'=>7])->assertOk();
        $this->send('customer','GET','dashboard')->assertJsonPath('data.ratingDue.id',$this->id);
        foreach ([0,6,1.5,'5',true] as $invalid) $rate($invalid)->assertUnprocessable();
        $jobs = DB::table('mobile_assignments')->where('id',$this->id);
        $jobs->update(['customer_id'=>$this->agent->id]);
        $rate(4)->assertNotFound();
        $jobs->update(['customer_id'=>$this->customer->id]);
        $rate(4)->assertOk()->assertJsonPath('data.stars',4);
        $rate(4)->assertOk();
        $rate(1)->assertStatus(409);
        $this->send('customer','GET','dashboard')->assertJsonPath('data.ratingDue',null);
        $this->assertDatabaseHas('mobile_assignments',['id'=>$this->id,'rider_stars'=>4,'state'=>'delivered']);
    }

    public function test_customer_confirmation_lookup_requires_exact_owned_transition_without_replaying_it(): void
    {
        $this->acceptedJob();
        $this->action('agent', 'collect', 3)->assertOk();
        $this->action('agent', 'release', 4)->assertOk();
        $this->action('driver', 'receive', 5)->assertOk();
        $this->action('driver', 'present', 6)->assertOk();
        $base = "/api/v1/mobile/customer/assignments/{$this->id}/confirmation";
        $url = $base.'?revision=7';
        $this->withToken($this->tokens['customer'])->getJson($base)->assertUnprocessable();
        $this->getJson($base.'?revision=0')->assertUnprocessable();
        $this->getJson($url)->assertNotFound();
        $this->assertDatabaseHas('mobile_assignments', ['id'=>$this->id, 'state'=>'awaiting_customer']);
        $receipt = $this->send('customer', 'POST', "assignments/{$this->id}/confirm",
            ['received'=>true, 'revision'=>7])->assertOk()->json('data');
        $entries = DB::table('operator_entries')->count();
        foreach ([1, 2] as $attempt) {
            $response = $this->getJson($url)->assertOk()
                ->assertExactJson(['data'=>$receipt + ['shipmentId'=>$this->shipment->id]]);
            $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        }
        $this->assertDatabaseCount('operator_entries', $entries);
        $this->assertSame(1, DB::table('mobile_dispatch_events')->where('assignment_id', $this->id)
            ->where('action', 'confirm')->count());
        $this->getJson($base.'?revision=6')->assertNotFound();
        $this->getJson($base.'?revision=8')->assertNotFound();
        $this->withToken($this->tokens['driver'])->getJson($url)->assertUnauthorized();
        $this->withToken($this->tokens['customer']);
        $job = DB::table('mobile_assignments')->where('id', $this->id);
        $replacement = (array) (clone $job)->first();
        $owner = $replacement['customer_id'];
        $job->update(['customer_id'=>$this->driver->id]);
        $this->getJson($url)->assertNotFound();
        $job->update(['customer_id'=>$owner]);
        $shipment = DB::table('shipments')->where('id', $this->shipment->id);
        $shipment->update(['client_id'=>$replacement['client_id'] + 100]);
        $this->getJson($url)->assertNotFound();
        $shipment->update(['client_id'=>$replacement['client_id']]);
        $this->getJson($url)->assertOk();
        unset($replacement['id']);
        $replacement['state'] = 'agent_offer';
        $replacement['active_shipment'] = $this->shipment->id;
        $newId = DB::table('mobile_assignments')->insertGetId($replacement);
        $this->getJson($url)->assertNotFound();
        DB::table('mobile_assignments')->where('id', $newId)->delete();
        $this->getJson($url)->assertOk();
        DB::table('mobile_dispatch_events')->where('receipt', $receipt['receipt'])->update(['user_id'=>$this->driver->id]);
        $this->getJson($url)->assertNotFound();
    }

    public function test_customer_inbox_receipt_requires_the_owners_committed_event(): void
    {
        $this->acceptedJob();
        $this->action('agent', 'collect', 3)->assertOk();
        $this->action('agent', 'release', 4)->assertOk();
        $this->action('driver', 'receive', 5)->assertOk();
        $this->action('driver', 'present', 6)->assertOk();
        $this->withToken($this->tokens['customer']);
        $url = "/api/v1/shipments/{$this->shipment->id}/proof-of-delivery";
        $this->getJson($url.'-document')->assertStatus(409);
        $this->getJson($url)->assertOk()->assertJsonPath('data', null);
        $receipt = $this->send('customer', 'POST', "assignments/{$this->id}/confirm",
            ['received'=>true,'revision'=>7])->assertOk()->json('data.receipt');
        $proof = $this->getJson($url)->assertOk()->assertJsonPath('data.receipt', $receipt)
            ->assertJsonPath('data.method', 'customer_confirmation')->json('data');
        $this->assertNotEmpty($proof['occurredAt']);
        $this->assertStringContainsString($receipt, $this->getJson($url.'-document')->assertOk()->json('data.content'));
        DB::table('mobile_dispatch_events')->where('receipt', $receipt)->update(['user_id'=>$this->driver->id]);
        $this->getJson($url.'-document')->assertStatus(409);
        $this->getJson('/api/v1/shipments/999999/proof-of-delivery')->assertNotFound();
    }

    public function test_customer_matching_window_requires_payment_and_current_ownership(): void
    {
        $branch = $this->shipment->branch_id;
        $s = Shipment::create(['code'=>'MATCH-2', 'status_id'=>Shipment::APPROVED_STATUS,
            'branch_id'=>$branch, 'client_id'=>$this->shipment->client_id, 'type'=>Shipment::DROPOFF,
            'shipping_date'=>now()->toDateString(), 'client_address'=>'Origin', 'reciver_address'=>'Destination']);
        config(['nwc_matching.enabled'=>true, 'nwc_matching.automatic'=>true,
            'nwc_matching.hubs'=>[$branch=>['lat'=>-15.387,'lon'=>28.31]],
            'nwc_matching.fleet'=>[1=>['capacity_g'=>5000,'vehicle'=>'agent']]]);
        $this->assertTrue(app(\Modules\Cargo\Services\Mobile\DeliveryMatching::class)->unavailableNow());
        $id = DB::table('mobile_match_requests')->insertGetId([
            'shipment_id'=>$s->id, 'active_shipment'=>$s->id, 'actor_id'=>$this->admin->id,
            'mass_g'=>1000,'fingerprint'=>str_repeat('a',64),'state'=>'waiting',
            'expires_at'=>now()->addMinute(),'created_at'=>now(),'updated_at'=>now(),
        ]);
        $stage = fn () => collect($this->send('customer','GET','dashboard')->assertOk()
            ->json('data.deliveryStages'))->firstWhere('shipmentId',(string)$s->id);
        $this->assertNull($stage());
        DB::table('shipments')->where('id',$s->id)->update(['paid'=>true]);
        $this->assertSame('matching',$stage()['stage']);
        $this->assertSame(['shipmentId','startedAt','stage','expiresAt'],array_keys($stage()));
        DB::table('mobile_match_requests')->where('id',$id)->update(['state'=>'expired','active_shipment'=>null,'expires_at'=>now()->subMinute()]);
        $this->assertSame('timed_out',$stage()['stage']);
        DB::table('mobile_match_requests')->where('id',$id)->update(['state'=>'cancelled']);
        $this->assertNull($stage());
        config(['nwc_matching.automatic'=>false]);
        $this->assertFalse(app(\Modules\Cargo\Services\Mobile\DeliveryMatching::class)->unavailableNow());
    }

    public function test_customer_search_stops_on_offer_expiry(): void
    {
        $rows = $this->send('customer', 'GET', 'dashboard')->assertOk()->json('data.deliveryStages');
        $this->assertSame(['shipmentId', 'startedAt', 'stage', 'expiresAt'], array_keys($rows[0]));
        $this->assertLessThan($rows[0]['expiresAt'], $rows[0]['startedAt']);
        $this->assertGreaterThan(now()->timestamp, $rows[0]['expiresAt']);
        DB::table('mobile_assignments')->where('id', $this->id)->update(['expires_at' => now()->subMinute()]);
        $this->send('customer', 'GET', 'dashboard')->assertJsonPath('data.deliveryStages.0.stage', 'timed_out');
    }

    public function test_dispatch_to_customer_confirmation_and_receipts(): void
    {
        $this->send('customer', 'GET', 'dashboard')->assertJsonPath('data.deliveryStages.0.stage', 'searching');
        $this->send('agent', 'GET', 'dashboard')->assertOk()->assertJsonPath('data.offers', 1);
        $this->send('driver', 'GET', 'assignments')->assertOk()->assertJsonCount(0, 'data.items');
        $this->action('agent', 'accept', 1)->assertStatus(409);
        $this->ready('agent');
        $this->ready('driver');
        $this->action('agent', 'accept', 1)->assertOk();
        $this->send('customer', 'GET', 'dashboard')->assertJsonPath('data.deliveryStages.0.stage', 'searching');
        $this->send('driver', 'GET', 'assignments')->assertJsonPath('data.items.0.stop', null);
        $this->action('driver', 'accept', 2)->assertOk();
        $this->send('customer', 'GET', 'dashboard')->assertJsonPath('data.deliveryStages.0.stage', 'assigned');
        $this->send('driver', 'GET', 'assignments')->assertJsonPath('data.items.0.stop.address', 'Destination');
        $this->action('agent', 'collect', 3, 'WRONG')->assertStatus(422);
        $this->send('agent', 'POST', "assignments/{$this->id}/scan", ['reference' => 'BOX-1'])
            ->assertOk()->assertJsonPath('data.custodian', null);
        $receipt = $this->action('agent', 'collect', 3)->assertOk()->json('data.receipt');
        $this->send('customer', 'GET', 'dashboard')->assertJsonPath('data.deliveryStages.0.stage', 'collected');
        $this->action('agent', 'collect', 3)->assertJsonPath('data.receipt', $receipt);
        $this->action('driver', 'receive', 4)->assertStatus(409);
        $this->action('agent', 'release', 4)->assertOk();
        $this->action('driver', 'receive', 5)->assertOk();
        $this->action('driver', 'present', 6)->assertOk();
        $this->assertSame(Shipment::RECIVED_STATUS, (int) $this->shipment->fresh()->status_id);
        $this->send('customer', 'GET', 'dashboard')->assertOk()->assertJsonPath('data.awaitingConfirmation.0.id', $this->id);
        $url = "assignments/{$this->id}/confirm";
        $body = ['received' => true, 'revision' => 7];
        $this->send('customer', 'POST', $url, $body)->assertStatus(419);
        $this->withHeader('X-CSRF-Token', $this->csrf);
        $this->send('customer', 'POST', $url, $body)->assertOk()->assertJsonPath('data.state', 'delivered');
        $this->send('customer', 'POST', $url, $body)->assertOk();
        $this->assertSame(Shipment::DELIVERED_STATUS, (int) $this->shipment->fresh()->status_id);
        $this->assertDatabaseCount('mobile_dispatch_events', 8);
        $this->assertDatabaseCount('shipment_log', 2);
        $this->withToken($this->tokens['customer'])->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(2, 'data');
        $this->send('driver', 'GET', 'dashboard')->assertJsonPath('data.today.delivered', 1);
        $this->send('agent', 'GET', 'activity?after=7')->assertJsonPath('data.events.0.state', 'delivered');
        $this->send('customer', 'GET', 'dashboard')->assertJsonPath('data.delivered', 1)->assertJsonPath('data.deliveryStages', []);
    }

    public function test_published_lookup_requires_acceptance_and_exact_assigned_status(): void
    {
        $path = 'deliveries/'.$this->shipment->id;
        $this->shipment->update(['status_id' => Shipment::CAPTAIN_ASSIGNED_STATUS]);
        $this->ready('agent');
        $this->ready('driver');
        $this->action('agent', 'accept', 1)->assertOk();
        $this->send('driver', 'GET', $path)->assertNotFound();
        $this->action('driver', 'accept', 2)->assertOk();
        $this->send('driver', 'GET', $path)->assertOk()->assertExactJson(['data' => [
            'id' => $this->shipment->id, 'code' => 'BOX-1', 'status_id' => 5,
        ]]);
        $this->shipment->update(['captain_id' => null]);
        $this->send('driver', 'GET', $path)->assertNotFound();
        $this->send('driver', 'GET', 'assignments')->assertJsonCount(0, 'data.items');
        $this->action('agent', 'collect', 3)->assertStatus(409);
    }

    public function test_availability_is_acknowledged_and_versioned_and_contacts_are_optional(): void
    {
        $this->ready('driver');
        $this->ready('driver');
        $this->send('driver', 'PUT', 'availability', ['available' => false, 'revision' => 0])->assertStatus(409);
        $this->send('driver', 'GET', 'dashboard')->assertOk()->assertJsonPath('data.availability.available', true)
            ->assertJsonPath('data.vehicle', null)->assertJsonPath('data.emergency', null);
        $this->send('agent', 'GET', 'dashboard')->assertJsonPath('data.availability.available', false);
        $this->send('agent', 'GET', 'assignments')->assertJsonPath('data.items.0.code', null)
            ->assertJsonPath('data.items.0.stop', null);
        $this->send('driver', 'GET', 'activity')->assertJsonCount(0, 'data.events');
        $this->send('agent', 'POST', "assignments/{$this->id}/scan", ['reference' => 'BOX-1'])->assertStatus(409);
    }

    public function test_expired_offer_can_be_reissued_and_declined_without_mutating_cargo(): void
    {
        $this->ready('agent');
        $this->travel(31)->minutes();
        $this->action('agent', 'accept', 1)->assertStatus(409);
        $this->send('agent', 'GET', 'assignments')->assertJsonCount(0, 'data.items');
        $this->id = $this->offer();
        $this->action('agent', 'decline', 1)->assertOk();
        $this->action('agent', 'accept', 1)->assertStatus(409);
        $this->assertSame(Shipment::APPROVED_STATUS, (int) $this->shipment->fresh()->status_id);
        $this->assertDatabaseCount('shipment_log', 0);
    }

    public function test_zero_collection_online_booking_cannot_bypass_clearance(): void
    {
        $service = \Modules\Cargo\Services\Mobile\LocalDeliveryBill::class;
        $this->assertTrue($service::cleared($this->shipment->fresh()));
        DB::table('shipments')->where('id', $this->shipment->id)->update(['booking_source'=>'online_booking']);
        $this->assertFalse($service::cleared($this->shipment->fresh()));
        $this->ready('agent');
        $this->action('agent', 'accept', 1)->assertStatus(409);
        $this->action('agent', 'decline', 1)->assertOk();
        $this->assertDatabaseHas('mobile_assignments', ['id'=>$this->id, 'state'=>'declined']);
    }

    public function test_operator_identity_exposes_only_current_access_version_for_recovery(): void
    {
        foreach (['agent', 'driver'] as $role) {
            $response = $this->send($role, 'GET', 'auth/me')->assertOk();
            $this->assertSame(app(MobileAccess::class)->version($this->$role, $role), $response->json('data.access_version'));
            $this->assertSame($this->$role->id, $response->json('data.user_id'));
        }
    }

    public function test_cross_app_tokens_archived_grants_and_production_are_denied(): void
    {
        $this->withToken($this->tokens['agent'])->getJson('/api/v1/mobile/driver/dashboard')->assertUnauthorized();
        $this->withToken($this->tokens['driver'])->getJson('/api/v1/mobile/customer/dashboard')->assertUnauthorized();
        $this->withToken($this->tokens['customer'])->getJson('/api/v1/mobile/agent/activity')->assertUnauthorized();
        $access = app(MobileAccess::class);
        $access->decide($this->admin, $this->agent->id, 'agent', ['action' => 'revoke',
            'reason' => 'Removed', 'version' => $access->latest($this->agent->id, 'agent')->id]);
        $this->send('agent', 'GET', 'assignments')->assertForbidden();
        $this->send('driver', 'GET', 'dashboard')->assertOk();
        $this->app->detectEnvironment(fn () => 'production');
        $this->send('driver', 'GET', 'dashboard')->assertNotFound();
        $this->send('customer', 'GET', 'dashboard')->assertNotFound();
    }

    public function test_customer_dashboard_reads_and_native_auth_scope(): void
    {
        foreach (['profile', 'bookings?per_page=50', 'invoices', 'shipments', 'notifications'] as $path) {
            $this->withToken($this->tokens['customer'])->getJson('/api/v1/'.$path)->assertOk();
            $this->withToken($this->tokens['driver'])->getJson('/api/v1/'.$path)->assertUnauthorized();
        }
    }
    private function configureRealtime(): void
    {
        config(['mobile_realtime.secret' => bin2hex(random_bytes(32)), 'mobile_realtime.key' => bin2hex(random_bytes(32))]);
    }

    private function ticketChannel(string $role): string
    {
        $response = $this->send($role, 'POST', 'realtime/token', ['channel' => 'untrusted'])->assertOk()
            ->assertJsonPath('data.expiresIn', 300)->assertJsonPath('data.url', Realtime::GATEWAY);
        $claims = JWT::decode($response->json('data.token'), new Key(config('mobile_realtime.secret'), 'HS256'));
        $this->assertSame([$claims->sub], $claims->channels);
        $this->assertMatchesRegularExpression('/^nwc\.[0-9a-f]{64}$/', $claims->sub);
        $this->assertSame('nwc-mobile', $claims->aud);
        $this->assertSame(300, $claims->exp - $claims->iat);
        return $claims->sub;
    }

    public function test_realtime_is_scoped_to_native_device_and_excludes_revoked_grants(): void
    {
        $this->send('agent', 'POST', 'realtime/token')->assertStatus(503);
        $this->configureRealtime();
        $this->withToken($this->tokens['agent'])->postJson('/api/v1/mobile/driver/realtime/token')->assertUnauthorized();
        $this->send('customer', 'POST', 'realtime/token')->assertStatus(419);
        $this->withHeader('X-CSRF-Token', $this->csrf);
        $channels = [];
        foreach (['customer','driver','agent'] as $role) $channels[$role] = $this->ticketChannel($role);
        $this->assertCount(3, array_unique($channels));
        $this->assertSame($channels['driver'], $this->ticketChannel('driver'));
        $access = app(MobileAccess::class);
        $access->decide($this->admin, $this->agent->id, 'agent', ['action' => 'revoke',
            'reason' => 'Removed', 'version' => $access->latest($this->agent->id, 'agent')->id]);
        $this->send('agent', 'POST', 'realtime/token')->assertForbidden();
        Http::fake();
        $this->assertSame(1, app(Realtime::class)->relay());
        Http::assertNothingSent();
        $this->send('driver', 'POST', 'auth/logout')->assertNoContent();
        $this->send('driver', 'POST', 'realtime/token')->assertUnauthorized();
        $this->app->detectEnvironment(fn () => 'production');
        $this->send('customer', 'POST', 'realtime/token')->assertNotFound();
    }

    public function test_relay_coalesces_signals_and_retries_outage_without_repeating_operations(): void
    {
        $this->configureRealtime();
        $this->withHeader('X-CSRF-Token', $this->csrf);
        $agent = $this->ticketChannel('agent');
        $driver = $this->ticketChannel('driver');
        $customer = $this->ticketChannel('customer');
        $calls = [];
        Http::fake(function ($request) use (&$calls) {
            $calls[] = $request->data();
            if (count($calls) === 1) return Http::response([], 503);
            return Http::response(['result' => ['responses' => array_fill(0, count($request['channels']), ['result' => []])]]);
        });
        $this->ready('agent');
        $relay = app(Realtime::class);
        try {
            $relay->relay();
            $this->fail('Expected publication failure');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('acknowledge', $error->getMessage());
        }
        $this->assertSame(2, $relay->relay());
        $this->assertSame($calls[0], $calls[1]);
        $this->assertSame(['channels' => [$agent], 'data' => ['type' => 'refresh']], $calls[1]);
        $this->assertSame(0, $relay->relay());
        $this->ready('driver');
        $this->action('agent', 'accept', 1)->assertOk();
        $this->assertSame(2, $relay->relay());
        $this->assertEqualsCanonicalizing([$agent, $driver], $calls[2]['channels']);
        $this->action('driver', 'accept', 2)->assertOk();
        $this->action('agent', 'collect', 3)->assertOk();
        $this->action('agent', 'release', 4)->assertOk();
        $this->action('driver', 'receive', 5)->assertOk();
        $this->assertSame(4, $relay->relay());
        $this->assertEqualsCanonicalizing([$agent, $driver, $customer], $calls[3]['channels']);
        $this->send('driver', 'PUT', 'availability', ['available' => false, 'revision' => 1])->assertOk();
        $this->assertSame(1, $relay->relay());
        $this->assertSame([$driver], $calls[4]['channels']);
        $this->send('agent','POST',"conversations/$this->id",$this->chatInput())->assertOk();
        $this->assertSame(1, $relay->relay());
        $this->assertSame(['type'=>'refresh'], $calls[5]['data']);
        $this->assertEqualsCanonicalizing([$agent, $driver, $customer], $calls[5]['channels']);
        $this->assertSame(0, $relay->relay());
        $this->assertDatabaseCount('shipment_log', 1);
    }

    private array $published = [];
    private bool $gatewayOffline = false;

    private function pickup(): string
    {
        $this->configureRealtime();
        Http::fake(function ($request) {
            $this->published[] = $request->data();
            if ($this->gatewayOffline) return Http::response([], 503);
            return Http::response(['result' => ['responses' => array_fill(0, count($request['channels']), ['result' => []])]]);
        });
        $this->withHeader('X-CSRF-Token', $this->csrf);
        $path = "assignments/{$this->id}/location";
        $this->send('customer', 'POST', "$path/request")->assertNotFound();
        $this->ready('agent');
        $this->ready('driver');
        $this->action('agent', 'accept', 1)->assertOk();
        $this->action('driver', 'accept', 2)->assertOk();
        $this->send('customer', 'POST', "$path/request")->assertNotFound();
        $this->send('agent', 'POST', 'current-stop/start', ['assignmentId' => $this->id, 'revision' => 3])->assertOk();
        return $path;
    }

    public function test_location_is_one_fresh_consented_sample_for_the_requesting_device(): void
    {
        $path = $this->pickup();
        $this->send('customer', 'GET', 'dashboard')->assertJsonPath('data.locationAssignments.0.id', $this->id);
        $requestId = $this->send('customer', 'POST', "$path/request")->assertOk()->json('data.requestId');
        $this->assertSame([$this->ticketChannel('agent')], $this->published[0]['channels']);
        $this->send('customer', 'POST', "$path/request")->assertStatus(429);
        $body = compact('requestId') + ['decision' => 'share', 'latitude' => -15.123456, 'longitude' => 28.456789,
            'capturedAt' => now()->timestamp, 'foreground' => true, 'accuracyMeters' => 12.5];
        $this->send('driver', 'POST', "$path/reply", $body)->assertForbidden();
        $this->send('agent', 'POST', "$path/reply", $body)->assertStatus(422);
        $body['consent'] = true;
        $this->send('agent', 'POST', "$path/reply", array_diff_key($body, ['accuracyMeters' => true]))->assertStatus(422);
        $this->send('agent', 'POST', "$path/reply", ['accuracyMeters' => 0] + $body)->assertStatus(422);
        $this->send('agent', 'POST', "$path/reply", ['capturedAt' => now()->timestamp - 24] + $body)->assertStatus(422);
        foreach (['foreground' => false, 'accuracyMeters' => 101, 'capturedAt' => now()->timestamp - 12, 'longitude' => -181] as $key => $value) {
            $this->send('agent', 'POST', "$path/reply", [$key => $value] + $body)->assertStatus(422);
        }
        $this->send('agent', 'POST', "$path/reply", $body)->assertOk();
        $this->send('agent', 'POST', "$path/reply", $body)->assertStatus(410);
        $this->assertSame([$this->ticketChannel('customer')], $this->published[1]['channels']);
        $this->assertStringNotContainsString('latitude', json_encode($this->published));
        $envelope = $this->published[1]['data']['envelope'];
        $this->send('customer', 'POST', "$path/read", ['envelope' => 'invalid'])->assertNotFound();
        $other = $this->postJson('/api/v1/auth/login', ['identifier' => $this->customer->email,
            'password' => 'fixture'])->assertOk()->json('meta.mobileSession');
        $this->withToken($other['token'])->withHeader('X-CSRF-Token', $other['csrfToken'])
            ->postJson("/api/v1/mobile/customer/$path/read", compact('envelope'))->assertNotFound();
        $this->withHeader('X-CSRF-Token', $this->csrf);
        $this->send('customer', 'POST', "$path/read", compact('envelope'))->assertOk()
            ->assertJsonPath('data.latitude', -15.123)->assertJsonPath('data.longitude', 28.457);
        $this->send('customer', 'POST', "$path/read", compact('envelope'))->assertStatus(410);
    }

    public function test_location_expires_and_cannot_follow_a_shipment_past_service(): void
    {
        $path = $this->pickup();
        $requestId = $this->send('customer', 'POST', "$path/request")->assertOk()->json('data.requestId');
        $this->travel(61)->seconds();
        $this->send('agent', 'POST', "$path/reply", compact('requestId') + ['decision' => 'decline'])->assertStatus(410);
        $this->action('agent', 'collect', 3)->assertOk();
        $this->send('customer', 'POST', "$path/request")->assertNotFound();
        $this->action('agent', 'release', 4)->assertOk();
        $this->action('driver', 'receive', 5)->assertOk();
        $this->send('driver', 'POST', 'current-stop/start', ['assignmentId' => $this->id, 'revision' => 6])->assertOk();
        $requestId = $this->send('customer', 'POST', "$path/request")->assertOk()->json('data.requestId');
        $this->assertSame([$this->ticketChannel('driver')], $this->published[1]['channels']);
        $this->send('driver', 'POST', "$path/reply", compact('requestId') + ['decision' => 'decline'])->assertOk();
        $this->action('driver', 'present', 6)->assertOk();
        $this->send('customer', 'POST', "$path/read", $this->published[2]['data'])->assertNotFound();
    }

    public function test_revocation_blocks_a_pending_location_and_production_does_not_enable_it(): void
    {
        $path = $this->pickup();
        $requestId = $this->send('customer', 'POST', "$path/request")->assertOk()->json('data.requestId');
        $access = app(MobileAccess::class);
        $access->decide($this->admin, $this->agent->id, 'agent', ['action' => 'revoke',
            'reason' => 'Removed', 'version' => $access->latest($this->agent->id, 'agent')->id]);
        $this->send('agent', 'POST', "$path/reply", compact('requestId') + ['decision' => 'decline'])->assertForbidden();
        $this->assertCount(1, $this->published);
        $this->app->detectEnvironment(fn () => 'production');
        $this->send('customer', 'POST', "$path/request")->assertNotFound();
    }

    public function test_dispatch_location_requires_dispatch_permission_and_is_separate_from_customer(): void
    {
        $path = $this->pickup();
        $base = "/api/v1/mobile/dispatch/$path";
        $this->withSession(["_token" => $this->csrf]);
        session()->save();
        $this->withCredentials()->withCookie(config("session.cookie"), session()->getId());
        $this->actingAs($this->customer)->postJson("$base/request")->assertForbidden();
        $this->actingAs($this->admin)->postJson("$base/ticket")->assertOk();
        $requestId = $this->postJson("$base/request")->assertOk()->json('data.requestId');
        $this->send('agent', 'POST', "$path/reply", compact('requestId') + ['decision' => 'decline'])->assertOk();
        $message = $this->published[1]['data'];
        $this->send('customer', 'POST', "$path/read", $message)->assertNotFound();
        $this->postJson("$base/read", $message)->assertOk()->assertJsonPath('data.status', 'unavailable');
    }

    public function test_stop_is_bound_to_the_selected_phone_and_ends_on_logout(): void
    {
        $path = $this->pickup();
        $first = $this->tokens['agent'];
        $this->tokens['agent'] = $this->postJson('/api/v1/mobile/agent/auth/login',
            ['identifier' => $this->agent->email, 'password' => 'fixture'])->assertOk()->json('data.access_token');
        $this->send('agent', 'GET', 'current-stop')->assertExactJson(['data' => ['busy' => true, 'currentStop' => null]]);
        $this->send('agent', 'POST', 'current-stop/start', ['assignmentId' => $this->id, 'revision' => 3])->assertStatus(409);
        $requestId = $this->send('customer', 'POST', "$path/request")->assertOk()->json('data.requestId');
        $this->send('agent', 'POST', "$path/reply", compact('requestId') + ['decision' => 'decline'])->assertForbidden();
        $this->tokens['agent'] = $first;
        $this->assertSame([$this->ticketChannel('agent')], $this->published[0]['channels']);
        $this->send('agent', 'POST', 'auth/logout')->assertNoContent();
        $this->send('customer', 'GET', 'dashboard')->assertJsonCount(0, 'data.locationAssignments');
        $this->send('customer', 'POST', "$path/request")->assertNotFound();
    }

    public function test_restart_invalidates_pending_responses_and_delayed_end_cannot_stop_new_session(): void
    {
        $path = $this->pickup();
        $start = ['assignmentId' => $this->id, 'revision' => 3];
        $sessionId = $this->send('agent', 'GET', 'current-stop')->assertOk()->json('data.currentStop.sessionId');
        $this->assertNotEmpty($sessionId);
        $this->send('agent', 'POST', 'current-stop/start', $start)->assertJsonPath('data.currentStop.sessionId', $sessionId);
        $this->send('driver', 'POST', 'current-stop/start', $start)->assertStatus(409);
        $this->send('agent', 'POST', 'current-stop/start', ['revision' => 1] + $start)->assertStatus(409);
        $requestId = $this->send('customer', 'POST', "$path/request")->assertOk()->json('data.requestId');
        $this->send('agent', 'POST', "$path/reply", compact('requestId') + ['decision' => 'decline'])->assertOk();
        $this->send('agent', 'POST', 'current-stop/end', compact('sessionId'))->assertJsonPath('data.currentStop', null);
        $new = $this->send('agent', 'POST', 'current-stop/start', $start)->assertOk()->json('data.currentStop.sessionId');
        $this->assertNotSame($sessionId, $new);
        $this->send('agent', 'POST', 'current-stop/end', compact('sessionId'))->assertJsonPath('data.currentStop.sessionId', $new);
        $this->send('customer', 'POST', "$path/read", $this->published[1]['data'])->assertNotFound();
        $this->travel(31)->minutes();
        $this->send('agent', 'GET', 'current-stop')->assertJsonPath('data.currentStop', null);
        $this->send('customer', 'POST', "$path/request")->assertNotFound();
        $this->action('agent', 'collect', 3)->assertOk();
    }

    public function test_two_customers_on_one_route_only_see_the_selected_delivery(): void
    {
        $this->pickup();
        $first = $this->id;
        $owner = User::create(['role' => 4, 'verified' => true, 'name' => 'Second',
            'email' => 'second@example.test', 'password' => bcrypt('fixture')]);
        config(['mobile_staging.otp_users' => config('mobile_staging.otp_users') + [$owner->id => $owner->email]]);
        $client = Client::create(['name' => 'Second', 'email' => $owner->email, 'user_id' => $owner->id,
            'code' => 872, 'responsible_mobile' => '+260970000002', 'is_archived' => 0]);
        $second = Shipment::create(['code' => 'BOX-2', 'status_id' => Shipment::APPROVED_STATUS,
            'branch_id' => $this->shipment->branch_id, 'client_id' => $client->id, 'type' => Shipment::DROPOFF,
            'shipping_date' => now()->toDateString(), 'client_address' => 'Pickup', 'reciver_address' => 'Another stop']);
        app(ShipmentDispatchService::class)->send($this->admin, $second->id, Driver::sole()->id);
        $next = app(Dispatch::class)->offer($second->id, $this->agent->id, $this->driver->id, 2, 30);
        foreach ([$first => 'BOX-1', $next => 'BOX-2'] as $id => $label) {
            $this->id = $id;
            if ($id === $next) {
                $this->action('agent', 'accept', 1)->assertOk();
                $this->action('driver', 'accept', 2)->assertOk();
            }
            $this->action('agent', 'collect', 3, $label)->assertOk();
            $this->action('agent', 'release', 4, $label)->assertOk();
            $this->action('driver', 'receive', 5, $label)->assertOk();
        }
        $sessionId = $this->send('driver', 'POST', 'current-stop/start', ['assignmentId' => $first, 'revision' => 6])
            ->assertOk()->json('data.currentStop.sessionId');
        $this->send('customer', 'POST', "assignments/$first/location/request")->assertOk();
        $start = ['assignmentId' => $next, 'revision' => 6];
        $this->send('driver', 'POST', 'current-stop/start', $start)->assertStatus(409);
        $other = $this->postJson('/api/v1/auth/login', ['identifier' => $owner->email,
            'password' => 'fixture'])->assertOk()->json('meta.mobileSession');
        $this->tokens['customer'] = $other['token'];
        $this->withHeader('X-CSRF-Token', $other['csrfToken']);
        $this->send('customer', 'GET', 'dashboard')->assertJsonCount(0, 'data.locationAssignments');
        foreach ([$first, $next] as $id) {
            $this->send('customer', 'POST', "assignments/$id/location/request")->assertNotFound();
        }
        $this->send('driver', 'POST', 'current-stop/end', compact('sessionId'))->assertOk();
        $this->send('driver', 'POST', 'current-stop/start', $start)->assertOk();
        $this->send('customer', 'POST', "assignments/$next/location/request")->assertOk();
        $this->assertCount(2, $this->published);
    }

    private function liveSetup(): array
    {
        $dir = getenv('NWC_LIVE_TEST_DIR');
        if (!$dir) $this->markTestSkipped('Requires disposable Redis. See deploy/location/README.md.');
        config(['mobile_live.prefix' => bin2hex(random_bytes(12)).':', 'mobile_live.socket' => $dir.'/check.sock', 'mobile_live.autoload' => $dir.'/usr/share/php/Predis/autoload.php']);
        $path = $this->pickup().'/live';
        $sessionId = $this->send('agent', 'GET', 'current-stop')->assertOk()->json('data.currentStop.sessionId');
        $start = compact('sessionId') + ['audiences' => ['customer'], 'consent' => true, 'foreground' => true];
        $this->send('agent', 'POST', "$path/start", ['consent' => false] + $start)->assertStatus(422);
        $this->send('driver', 'POST', "$path/start", $start)->assertForbidden();
        $liveId = $this->send('agent', 'POST', "$path/start", $start)->assertOk()
            ->assertJsonPath('data.demandUntil', 0)->json('data.liveId');
        $this->send('agent', 'POST', "$path/start", $start)->assertStatus(409);
        $identity = compact('liveId', 'sessionId') + ['foreground' => true];
        $fix = $identity + ['latitude' => -15.123456, 'longitude' => 28.456789, 'accuracyMeters' => 12.5,
            'sequence' => 1, 'capturedAt' => now()->timestamp];
        return [$path, $identity, $fix];
    }

    public function test_live_updates_require_demand_and_never_publish_coordinates_on_the_socket(): void
    {
        [$path, $identity, $fix] = $this->liveSetup();
        $this->send('agent', 'POST', "$path/update", $fix)->assertStatus(409);
        $this->send('customer', 'POST', "$path/snapshot")->assertStatus(410);
        $this->send('customer', 'POST', "$path/watch")->assertOk()->assertJsonPath('data.position', null);
        $this->assertSame(['channels' => [$this->ticketChannel('agent')], 'data' => ['type' => 'location.demand']], $this->published[1]);
        $this->assertGreaterThan(now()->timestamp, $this->send('agent', 'POST', "$path/renew", $identity)->assertOk()->json('data.demandUntil'));
        foreach (['latitude' => 91, 'accuracyMeters' => 0, 'capturedAt' => now()->timestamp - 25,
            'capturedAtFuture' => now()->timestamp + 60, 'foreground' => false, 'sequence' => 0] as $key => $value) {
            $this->send('agent', 'POST', "$path/update", [str_replace('Future', '', $key) => $value] + $fix)->assertStatus(422);
        }
        $this->send('agent', 'POST', "$path/update", $fix)->assertOk();
        $this->assertSame(['channels' => [$this->ticketChannel('customer')], 'data' => ['type' => 'location.changed']], $this->published[2]);
        $this->send('agent', 'POST', "$path/update", $fix)->assertStatus(409);
        $this->send('customer', 'POST', "$path/snapshot")->assertOk()->assertJsonPath('data.position.latitude', -15.1235)
            ->assertJsonPath('data.position.longitude', 28.4568)->assertJsonPath('data.position.sequence', 1);
        $this->travel(2)->seconds();
        $next = ['sequence' => 2, 'capturedAt' => now()->timestamp] + $fix;
        $this->send('agent', 'POST', "$path/update", $next)->assertStatus(429);
        $this->travel(5)->seconds();
        $this->send('agent', 'POST', "$path/update", $next)->assertOk();
        $this->send('customer', 'POST', "$path/watch")->assertOk()->assertJsonPath('data.position.sequence', 2);
        $this->send('customer', 'POST', "$path/unwatch")->assertOk();
        $this->send('agent', 'POST', "$path/renew", $identity)->assertOk()->assertJsonPath('data.demandUntil', 0);
        $this->send('agent', 'POST', "$path/update", $fix)->assertStatus(409);
        $this->send('customer', 'POST', "$path/watch")->assertOk()->assertJsonPath('data.position', null);
        $this->send('agent', 'POST', "$path/end", $identity)->assertOk();
        $this->send('customer', 'POST', "$path/watch")->assertStatus(410);
        $this->send('agent', 'POST', "$path/renew", $identity)->assertStatus(410);
    }

    public function test_live_audience_expiry_and_stop_boundaries(): void
    {
        [$path, $identity, $fix] = $this->liveSetup();
        $this->withSession(['_token' => $this->csrf]);
        session()->save();
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId())->actingAs($this->admin);
        $this->postJson("/api/v1/mobile/dispatch/$path/watch")->assertNotFound();
        $this->send('customer', 'POST', "$path/watch")->assertOk();
        $this->send('agent', 'POST', "$path/update", $fix)->assertOk();
        $this->travel(46)->seconds();
        $this->send('customer', 'POST', "$path/snapshot")->assertStatus(410);
        $this->send('agent', 'POST', "$path/renew", $identity)->assertJsonPath('data.demandUntil', 0);
        $this->send('customer', 'POST', "$path/watch")->assertOk()->assertJsonPath('data.position', null);
        $this->action('agent', 'collect', 3)->assertOk();
        $this->send('customer', 'POST', "$path/snapshot")->assertNotFound();
        $this->send('agent', 'POST', "$path/renew", $identity)->assertNotFound();
    }

    public function test_driver_can_share_with_dispatch_only_and_revoke_by_ending_the_stop(): void
    {
        [$path] = $this->liveSetup();
        $this->action('agent', 'collect', 3)->assertOk();
        $this->action('agent', 'release', 4)->assertOk();
        $this->action('driver', 'receive', 5)->assertOk();
        $sessionId = $this->send('driver', 'POST', 'current-stop/start', ['assignmentId' => $this->id, 'revision' => 6])
            ->assertOk()->json('data.currentStop.sessionId');
        $args = compact('sessionId') + ['foreground' => true, 'consent' => true, 'audiences' => ['dispatch']];
        $liveId = $this->send('driver', 'POST', "$path/start", $args)->assertOk()->json('data.liveId');
        $this->send('customer', 'POST', "$path/watch")->assertNotFound();
        $this->withSession(['_token' => $this->csrf]);
        session()->save();
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        $base = "/api/v1/mobile/dispatch/$path";
        $this->actingAs($this->customer)->postJson("$base/watch")->assertForbidden();
        $this->actingAs($this->admin)->postJson("$base/watch")->assertOk();
        $fix = compact('liveId','sessionId') + ['foreground' => true, 'sequence' => 1,
            'latitude' => -15, 'longitude' => 28, 'accuracyMeters' => 20, 'capturedAt' => now()->timestamp];
        $this->send('driver', 'POST', "$path/update", $fix)->assertOk();
        $this->postJson("$base/snapshot")->assertJsonPath('data.position.sequence', 1);
        $this->send('driver', 'POST', 'current-stop/end', compact('sessionId'))->assertOk();
        $this->postJson("$base/snapshot")->assertNotFound();
        $this->send('driver', 'POST', "$path/update", $fix)->assertNotFound();
    }

    public function test_live_rate_limit_does_not_consume_the_standard_mobile_budget(): void
    {
        [$path, $identity] = $this->liveSetup();
        $this->send('customer', 'POST', "$path/watch")->assertOk();
        for ($i = 1; $i < 36; $i++) $this->send('customer', 'POST', "$path/snapshot")->assertOk();
        for ($i = 0; $i < 205; $i++) $this->send('customer', 'POST', "$path/snapshot")->assertStatus(429);
        // The entire IP is at the edge limit, including another authenticated device.
        $this->send('agent', 'POST', "$path/renew", $identity)->assertStatus(429);
        $this->send('customer', 'POST', "$path/unwatch")->assertOk();
        $this->send('agent', 'POST', "$path/end", $identity)->assertOk();
        $this->send('driver', 'GET', 'dashboard')->assertOk();
        $this->send('agent', 'GET', 'assignments')->assertOk();
    }

    public function test_live_store_failure_does_not_break_custody(): void
    {
        $path = $this->pickup().'/live';
        config(['mobile_live.socket' => null]);
        $this->send('customer', 'POST', "$path/watch")->assertStatus(503);
        $this->action('agent', 'collect', 3)->assertOk();
    }

    public function test_ticket_budget_is_device_scoped_behind_shared_wifi(): void
    {
        $this->configureRealtime();
        for ($i = 0; $i < 15; $i++) $this->send('driver', 'POST', 'realtime/token')->assertOk();
        $this->send('driver', 'POST', 'realtime/token')->assertStatus(429);
        $this->send('agent', 'POST', 'realtime/token')->assertOk();
        $this->withHeader('X-CSRF-Token', $this->csrf);
        $this->send('customer', 'POST', 'realtime/token')->assertOk();
        $this->send('driver', 'GET', 'dashboard')->assertOk();
    }

    public function test_live_snapshot_checks_session_and_csrf_without_writing_on_every_read(): void
    {
        [$path] = $this->liveSetup();
        $this->withHeader('X-CSRF-Token', 'invalid');
        $this->send('customer', 'POST', "$path/watch")->assertStatus(419);
        $this->withHeader('X-CSRF-Token', $this->csrf);
        $this->send('customer', 'POST', "$path/watch")->assertOk();
        $writes = 0;
        DB::listen(function ($query) use (&$writes) {
            if (str_starts_with(strtolower($query->sql), 'update') && str_contains($query->sql, 'customer_portal_bff_sessions')) $writes++;
        });
        $this->travel(15)->seconds();
        $this->send('customer', 'POST', "$path/snapshot")->assertOk();
        $this->assertSame(0, $writes);
        $this->travel(46)->seconds();
        $this->send('customer', 'POST', "$path/watch")->assertOk();
        $this->assertSame(1, $writes);
        DB::table('customer_portal_bff_sessions')->where('user_id', $this->customer->id)->update(['revoked_at' => now()]);
        $this->send('customer', 'POST', "$path/snapshot")->assertUnauthorized();
    }

    public function test_gateway_failure_pauses_optional_signals_and_recovers_without_losing_state(): void
    {
        [$path, $identity, $fix] = $this->liveSetup();
        $this->gatewayOffline = true;
        $this->send('customer', 'POST', "$path/watch")->assertOk();
        $this->assertCount(2, $this->published);
        $this->send('agent', 'POST', "$path/update", $fix)->assertOk();
        $this->assertCount(2, $this->published);
        $this->send('customer', 'POST', "$path/snapshot")->assertJsonPath('data.position.sequence', 1);
        $this->travel(6)->seconds();
        $this->gatewayOffline = false;
        $this->send('agent', 'POST', "$path/update", ['sequence' => 2, 'capturedAt' => now()->timestamp] + $fix)->assertOk();
        $this->assertSame(['type' => 'location.changed'], $this->published[2]['data']);
        $this->send('agent', 'POST', "$path/end", $identity)->assertOk();
    }

    private function reconciliation(string $role = 'agent', ?int $user = null): array
    {
        $operator = \Modules\Cargo\Services\Mobile\Operator::current($user ?? $this->$role->id, $role);
        $wallet = new \Modules\Cargo\Services\Mobile\OperatorWallet($operator);
        return (new \Modules\Users\Services\OperatorReconciliation($wallet))->report($wallet->summary());
    }

    public function test_wallet_reconciliation_catches_offsetting_errors_and_missing_credits_without_writes(): void
    {
        $terms = $this->terms('agent', []);
        $scope = ['terms_id' => $terms, 'user_id' => $this->agent->id, 'role' => 'agent', 'created_at' => now()];
        foreach ([900, 1100, null] as $amount) {
            $id = (string) \Illuminate\Support\Str::uuid();
            DB::table('operator_purchases')->insert($scope + [
                'id' => $id, 'request_id' => $id, 'fingerprint' => 'fixture', 'status' => 'credited', 'amount_minor' => 1000,
            ]);
            if ($amount) DB::table('operator_entries')->insert($scope + [
                'reference' => 'purchase:'.$id, 'amount_minor' => $amount, 'kind' => 'purchase',
            ]);
        }
        $this->fund($terms, 1000);
        $report = $this->reconciliation();
        $row = $report['rows']['purchase'];
        $this->assertSame(3000, $row['posted']);
        $this->assertSame(3000, $row['expected']);
        $this->assertSame(1, $row['missing']);
        $this->assertSame(1, $row['unlinked']);
        $this->assertSame(2, $row['mismatched']);
        $this->assertSame(4, $report['issues']);
        $this->assertCount(4, $report['examples']);
        $this->assertSame('purchase:'.$id, collect($report['examples'])->firstWhere('issue', 'Missing')->reference);
        $this->assertDatabaseCount('operator_entries', 3);
    }

    private function terms(string $role, array $settings): int
    {
        $grant = app(MobileAccess::class)->latest($this->$role->id,$role);
        $rules = $settings + ['mode'=>'balance','engagement'=>'external','minimum'=>100,'fee'=>0,'fee_bps'=>0,
            'commission'=>0,'commission_bps'=>0,'cutoff'=>'00:00','alert'=>200,'topup_min'=>100,'topup_max'=>100000];
        return DB::table('operator_terms')->insertGetId(['user_id'=>$grant->user_id,'role'=>$role,'grant_id'=>$grant->id,
            'previous'=>0,'rules'=>json_encode($rules),'author'=>$this->admin->id,'reason'=>'test','status'=>'approved']);
    }

    private function fund(int $terms, int $amount): void
    {
        $row = DB::table('operator_terms')->find($terms);
        DB::table('operator_entries')->insert(['terms_id'=>$terms,'user_id'=>$row->user_id,'role'=>$row->role,
            'amount_minor'=>$amount,'kind'=>'purchase','reference'=>uniqid(),'created_at'=>now()]);
    }

    public function test_float_balance_never_expires_or_charges_and_exempt_driver_is_independent(): void
    {
        $id = $this->terms('agent',[]);
        $this->terms('driver',['mode'=>'exempt','engagement'=>'internal','minimum'=>0]);
        $this->ready('driver');
        $this->send('agent','PUT','availability',['available'=>true,'revision'=>0])->assertStatus(409);
        $this->send('agent','GET','wallet')->assertOk()->assertJsonPath('data.reasonCode','FLOAT_REQUIRED');
        $this->fund($id,100);
        $this->ready('agent');
        $this->travel(180)->days();
        $this->send('agent','GET','wallet')->assertOk()->assertJsonPath('data.availableMinor',100)->assertJsonPath('data.eligible',true);
        $this->assertDatabaseCount('operator_entries',1);
    }

    public function test_float_daily_confirmation_is_once_and_exact_balance_covers_the_day(): void
    {
        $this->fund($this->terms('agent',['mode'=>'daily','minimum'=>0,'fee'=>500]),500);
        $state = $this->send('agent','GET','wallet')->assertOk()->json('data');
        $this->send('agent','PUT','availability',['available'=>true,'revision'=>0])->assertStatus(409);
        foreach (['feeMinor'=>true,'termsId'=>true,'confirmUntil'=>'expired'] as $key=>$bad) {
            $this->send('agent','PUT','availability',['available'=>true,'revision'=>0,'float'=>[$key=>$bad]+$state])
                ->assertStatus(409);
        }
        $this->assertDatabaseCount('operator_entries',1);
        $input = ['available'=>true,'revision'=>0,'float'=>$state];
        $this->send('agent','PUT','availability',$input)->assertOk();
        $this->send('agent','PUT','availability',$input)->assertOk();
        $this->send('agent','PUT','availability',['available'=>false,'revision'=>1])->assertOk();
        $this->send('agent','PUT','availability',['available'=>true,'revision'=>2])->assertOk();
        $this->send('agent','GET','wallet')->assertJsonPath('data.availableMinor',0)->assertJsonPath('data.eligible',true);
        $this->assertSame(-500, $this->reconciliation()['rows']['daily']['expected']);
        $this->assertSame(0, $this->reconciliation()['rows']['daily']['mismatched']);
        DB::table('operator_entries')->where('kind','daily')->update(['amount_minor'=>-400]);
        $this->assertSame(1, $this->reconciliation()['rows']['daily']['mismatched']);
        DB::table('operator_entries')->where('kind','daily')->update(['amount_minor'=>-500]);
        $this->travel(1)->days();
        $this->send('agent','GET','dashboard')->assertJsonPath('data.availability.available',false);
        $this->assertDatabaseCount('operator_entries',2);
    }

    public function test_float_reservation_does_not_interrupt_custody_and_retries_are_free(): void
    {
        $this->fund($this->terms('agent',['mode'=>'fixed','fee'=>500,'commission'=>250]),600);
        $this->ready('agent');
        $this->ready('driver');
        $quote = $this->send('agent','GET','assignments')->assertOk()->json('data.items.0.floatQuote');
        $this->action('agent','accept',1)->assertStatus(409);
        $body = ['revision'=>1,'action'=>'accept','float'=>$quote];
        for ($i=0;$i<2;$i++) $this->send('agent','POST',"assignments/$this->id/actions",$body)->assertOk();
        $this->send('agent','GET','wallet')->assertJsonPath('data.reservedMinor',500)->assertJsonPath('data.availableMinor',100);
        $this->send('agent','GET','dashboard')->assertJsonPath('data.availability.available',false);
        $this->action('driver','accept',2)->assertOk();
        $this->action('agent','collect',3)->assertOk();
        $this->action('agent','release',4)->assertOk();
        $this->action('driver','receive',5)->assertOk();
        $this->action('driver','present',6)->assertOk();
        $this->withHeader('X-CSRF-Token',$this->csrf);
        for ($i=0;$i<2;$i++) $this->send('customer','POST',"assignments/$this->id/confirm",['received'=>true,'revision'=>7])->assertOk();
        $this->send('agent','GET','wallet')->assertJsonPath('data.reservedMinor',0)->assertJsonPath('data.availableMinor',100)
            ->assertJsonPath('data.pendingCommissionMinor',250);
        $this->assertDatabaseCount('operator_entries',3);
    }

    public function test_mobile_money_network_selection_is_distinct_from_confirmed_collection(): void
    {
        $this->withToken($this->tokens['customer'])->withHeader('X-CSRF-Token', $this->csrf);
        $bill = \App\Models\Transxn::create(['shipment_id' => $this->shipment->id, 'receipt_number' => 'NET-1',
            'total' => 100, 'currency' => 'ZMW', 'status' => 'pending']);
        $this->configureLiveCollections();
        $path = '/api/v1/payments/intents';
        $input = ['invoiceId' => $bill->id, 'method' => 'mobile-money', 'phone' => '+260977000000',
            'idempotencyKey' => (string) \Illuminate\Support\Str::uuid()];
        Http::fake(fn ($request) => Http::response(['referenceId' => $request['referenceId'],
            'status' => 'Successful', 'type' => 'Collection', 'amount' => '100.00', 'currency' => 'ZMW',
            'paymentType' => 'AirtelMoney']));
        $this->getJson("/api/v1/payments/invoices/$bill->id/checkout")->assertOk()
            ->assertJsonPath('data.mobileMoneyNetworks', ['airtel', 'mtn', 'zamtel']);
        foreach (['bank', 'Lipila', ['mtn'], ''] as $invalid) {
            $this->postJson($path, ['network' => $invalid] + $input)->assertUnprocessable();
        }
        Http::assertNothingSent();
        foreach (['MTN', 'mtn'] as $network) {
            $this->postJson($path, ['network' => $network] + $input)->assertCreated()
                ->assertJsonPath('data.network', 'mtn')->assertJsonPath('data.selectedNetwork', 'mtn')
                ->assertJsonPath('data.confirmedNetwork', 'airtel')->assertJsonPath('data.paymentChannel', 'online')
                ->assertJsonPath('data.paymentMethodLabel', 'Mobile money · Airtel')
                ->assertJsonPath('data.method', 'mobile-money')->assertJsonPath('data.provider', 'lipila');
        }
        $this->postJson($path, ['network' => 'Zamtel'] + $input)->assertUnprocessable();
        $this->getJson('/api/v1/invoices')->assertOk()->assertJsonPath('data.0.confirmedNetwork', 'airtel')
            ->assertJsonPath('data.0.shipmentCode', $this->shipment->code);
        $this->getJson('/api/v1/shipments/'.$this->shipment->id.'/payments')->assertOk()
            ->assertJsonPath('data.invoiceId', (string) $bill->id)
            ->assertJsonPath('data.status', 'Paid')
            ->assertJsonPath('data.remaining.amountMinor', 0);
        $this->getJson("/api/v1/invoices/$bill->id")->assertOk()->assertJsonPath('data.paymentMethodLabel', 'Mobile money · Airtel');
        $document = $this->getJson("/api/v1/invoices/$bill->id/receipt-document")->assertOk()
            ->assertJsonPath('data.mimeType', 'text/html;charset=utf-8')->json('data.content');
        $this->assertStringContainsString('Mobile money · Airtel', $document);
        $this->assertStringNotContainsString('Lipila mobile money', $document);
        $this->assertDatabaseHas('shipment_payment_receipts', ['method_of_payment' => 'Lipila mobile money']);
        $this->assertDatabaseCount('shipment_payment_receipts', 1);
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'));
    }

    public function test_mobile_money_network_does_not_infer_a_carrier_from_an_offline_method_or_a_phone(): void
    {
        $intent = new \Modules\CustomerPortalApi\Models\PortalPaymentIntent([
            'method' => 'mobile-money', 'provider' => 'lipila', 'status' => 'succeeded',
            'billing_snapshot' => ['network' => 'mtn'], 'intent_id' => 'sample', 'amount_minor' => 100, 'currency' => 'ZMW']);
        $service = \Modules\CustomerPortalApi\Services\MobileMoney::class;
        $event = ['referenceId' => 'sample', 'type' => 'Collection', 'amount' => 1,
            'currency' => 'ZMW', 'status' => 'Successful', 'paymentType' => 'MTNMoney'];
        $this->assertSame('mtn', $service::reportedNetwork($intent, $event));
        foreach (['amount' => 10, 'type' => 'Disbursement', 'currency' => 'USD', 'status' => 'Pending',
            'referenceId' => 'another', 'paymentType' => 'MobileMoney'] as $key => $value) {
            $this->assertNull($service::reportedNetwork($intent, [$key => $value] + $event));
        }
        $this->assertSame('Mobile money', $service::details($intent)['paymentMethodLabel']);
        $this->assertNull($service::details($intent)['confirmedNetwork']);
        $bill = \App\Models\Transxn::create(['shipment_id' => $this->shipment->id, 'total' => 1,
            'currency' => 'ZMW', 'receipt_number' => 'OFFLINE', 'status' => 'completed']);
        \App\Models\NwcReceipt::create(['shipment_id' => $this->shipment->id, 'receipt_number' => 'OFFLINE',
            'method_of_payment' => 'airtel', 'bill_kwacha' => 1, 'payment_currency' => 'ZMW']);
        $data = $this->withToken($this->tokens['customer'])->getJson('/api/v1/invoices/'.$bill->id)
            ->assertOk()->assertJsonPath('data.paymentMethod', 'airtel')->json('data');
        $this->assertArrayNotHasKey('paymentChannel', $data);
        $this->assertArrayNotHasKey('confirmedNetwork', $data);
    }

    public function test_phase_three_customer_wallet_is_read_only_and_checkout_is_price_bound(): void
    {
        $this->withToken($this->tokens['customer'])->withHeader('X-CSRF-Token',$this->csrf);
        $this->getJson('/api/v1/wallet')->assertOk();
        $this->postJson('/api/v1/wallet/top-ups',['amount'=>500])->assertForbidden();
        $this->assertDatabaseCount('customer_portal_wallet_ledger',0);
        $this->getJson('/api/v1/wallet/transactions')->assertOk()->assertJsonCount(0,'data');
        $bill = \App\Models\Transxn::create(['shipment_id'=>$this->shipment->id,'receipt_number'=>'TEST-3',
            'total'=>100,'currency'=>'ZMW','status'=>'pending']);
        $checkout = '/api/v1/payments/invoices/'.$bill->id.'/checkout';
        $url = '/api/v1/payments/intents';
        $input = ['invoiceId'=>$bill->id,'method'=>'mobile-money','phone'=>'0977000000',
            'idempotencyKey'=>(string) \Illuminate\Support\Str::uuid()];
        config(['customerportalapi.payment_provider'=>'lipila','lipila.base_url'=>'https://api.lipila.io',
            'lipila.callback_url'=>'https://staging.newworldcargo.com/callback','lipila.enabled'=>true,
            'lipila.secret_key'=>'fixture','lipila.webhook_secret'=>base64_encode(random_bytes(32))]);
        $provider = 'Pending';
        Http::fake(function ($request) use (&$provider) {
            return Http::response(['referenceId'=>$request['referenceId'],'status'=>$provider,
                'amount'=>'105.00','currency'=>'ZMW','type'=>'Collection']);
        });
        $this->getJson($checkout)->assertOk()->assertJsonPath('data.methods',[]);
        $this->postJson($url,$input)->assertStatus(503);
        config(['lipila.base_url'=>'https://api.lipila.dev']);
        $this->postJson($url,['method'=>'wallet']+$input)->assertStatus(422);
        $this->postJson($url,['method'=>'card']+$input)->assertStatus(422);
        $this->postJson($url,$input)->assertStatus(422);
        $this->getJson($checkout)->assertOk()->assertJsonPath('data.methods',['mobile-money']);
        $bill->update(['total'=>105]);
        $this->postJson($url,$input)->assertStatus(422);
        Http::assertNothingSent();
        $this->getJson($checkout)->assertJsonPath('data.amount.amountMinor',10500);
        for ($i=0;$i<2;$i++) $this->postJson($url,$input)->assertCreated()->assertJsonPath('data.amount.amountMinor',10500);
        $latest = '/api/v1/payments/invoices/'.$bill->id.'/intent';
        $receipt = '/api/v1/invoices/'.$bill->id.'/receipt-document';
        $this->getJson($receipt)->assertStatus(409);
        $id = $this->getJson($latest)->assertOk()->assertJsonPath('data.status','processing')
            ->assertJsonPath('data.invoiceId',(string) $bill->id)->json('data.id');
        $alias = (string) \Illuminate\Support\Str::uuid();
        $this->postJson($url, ['idempotencyKey'=>$alias] + $input, ['Idempotency-Key'=>$alias])
            ->assertCreated()->assertJsonPath('data.id', $id);
        $exact = '/api/v1/payments/invoices/'.$bill->id.'/requests/'.$alias;
        $requestStatus = '/api/v1/payments/invoices/'.$bill->id.'/requests/'.$input['idempotencyKey'];
        $this->getJson($requestStatus)->assertOk()->assertJsonPath('data.id',$id)->assertJsonPath('data.status','processing');
        $resolved = $this->getJson($exact)->assertOk()->assertJsonPath('data.id', $id)->json('data');
        if ($path = getenv('NWC_MOBILE_FIXTURES')) {
            file_put_contents($path.'.intent', json_encode($resolved, JSON_THROW_ON_ERROR));
            file_put_contents($path.'.request', $alias);
        }
        $provider = 'Successful';
        \Modules\CustomerPortalApi\Models\PortalPaymentIntent::where('intent_id',$id)->update(['last_checked_at'=>null]);
        $this->getJson($url.'/'.$id)->assertOk()->assertJsonPath('data.status','succeeded');
        $this->getJson($latest)->assertOk()->assertJsonPath('data.status','succeeded');
        $this->getJson($exact)->assertOk()->assertJsonPath('data.status','succeeded');
        $this->getJson($requestStatus)->assertOk()->assertJsonPath('data.id',$id)->assertJsonPath('data.status','succeeded');
        $this->getJson('/api/v1/invoices/'.$bill->id)->assertOk()->assertJsonPath('data.status','paid');
        $this->getJson($receipt)->assertOk()->assertSee('105.00');
        $this->assertDatabaseCount('shipment_payment_receipts',1);
        $this->assertCount(1,Http::recorded(fn ($request) => $request->method()==='POST'));
    }

    public function test_phase_three_purchase_limits_and_pending_recovery(): void
    {
        $this->terms('agent',['topup_min'=>500,'topup_max'=>1500]);
        config(['lipila.base_url'=>'https://api.lipila.dev','lipila.callback_url'=>'https://staging.newworldcargo.com/callback',
            'lipila.enabled'=>true,'lipila.secret_key'=>'fixture','lipila.webhook_secret'=>base64_encode(random_bytes(32))]);
        Http::fake(fn () => Http::response([],504));
        $input = ['phone'=>'0977000000','requestId'=>(string) \Illuminate\Support\Str::uuid()];
        foreach ([499,1501,500.5] as $amount) {
            $this->send('agent','POST','wallet/purchases',['amountMinor'=>$amount]+$input)->assertUnprocessable();
        }
        Http::assertNothingSent();
        $id = $this->send('agent','POST','wallet/purchases',['amountMinor'=>500]+$input)->assertOk()->json('data.id');
        $this->send('agent','POST','wallet/purchases',['amountMinor'=>1500,'requestId'=>(string) \Illuminate\Support\Str::uuid()]+$input)->assertStatus(409);
        $this->send('agent','GET','wallet')->assertJsonPath('data.pendingPurchase.id',$id)
            ->assertJsonPath('data.purchasesEnabled',false)->assertJsonPath('data.availableMinor',0);
        Http::assertSentCount(1);
    }

    public function test_phase_three_statement_cursor_survives_new_activity(): void
    {
        $terms = $this->terms('agent',[]);
        foreach ([100,200,300] as $amount) $this->fund($terms,$amount);
        $first = $this->send('agent','GET','wallet?limit=2')->assertOk()->assertJsonCount(2,'data.entries')->json('data');
        $this->assertSame([300,200],array_column($first['entries'],'amountMinor'));
        $this->assertNotEmpty($first['entries'][0]['reference']);
        $this->fund($terms,400);
        $this->send('agent','GET','wallet?before='.$first['nextBefore'])->assertOk()
            ->assertJsonCount(1,'data.entries')->assertJsonPath('data.entries.0.amountMinor',100)->assertJsonPath('data.nextBefore',null);
        $this->send('driver','GET','wallet')->assertJsonCount(0,'data.entries');
        $this->send('agent','GET','wallet?limit=51')->assertUnprocessable();
    }

    public function test_float_purchase_is_verified_scoped_and_idempotent(): void
    {
        $this->terms('agent',[]);
        app(MobileAccess::class)->decide($this->admin,$this->agent->id,'driver',[
            'branch_id'=>$this->shipment->branch_id,'action'=>'grant','version'=>0,'reason'=>'Verify dual membership',
            'confirm_link'=>1,'responsible_mobile'=>'970000001','country_code'=>'260',
            'responsible_name'=>'Owner','national_id'=>'test-dual']);
        $this->tokens['driver'] = $this->postJson('/api/v1/mobile/driver/auth/login',[
            'identifier'=>$this->agent->email,'password'=>'fixture'])->assertOk()->json('data.access_token');
        config(['lipila.base_url'=>'https://api.lipila.dev','lipila.callback_url'=>'https://staging.newworldcargo.com/callback',
            'lipila.enabled'=>true,'lipila.secret_key'=>'fixture','lipila.webhook_secret'=>base64_encode(random_bytes(32))]);
        Http::fake(function ($request) {
            if ($request->method()==='POST') return Http::response(['accepted'=>true]);
            return Http::response(['referenceId'=>$request['referenceId'],'status'=>'Successful','amount'=>'20.00',
                'currency'=>'ZMW','type'=>'Collection']);
        });
        $input = ['phone'=>'0977000000','amountMinor'=>2000,'requestId'=>(string) \Illuminate\Support\Str::uuid()];
        $id = $this->send('agent','POST','wallet/purchases',$input)->assertOk()->json('data.id');
        $this->send('agent','POST','wallet/purchases',$input)->assertJsonPath('data.id',$id);
        $this->send('agent','POST','wallet/purchases',['amountMinor'=>3000]+$input)->assertStatus(409);
        $this->assertDatabaseCount('operator_entries',0);
        $this->send('driver','POST',"wallet/purchases/$id/verify")->assertNotFound();
        for ($i=0;$i<2;$i++) $this->send('agent','POST',"wallet/purchases/$id/verify")->assertOk()->assertJsonPath('data.status','credited');
        Http::assertSentCount(2);
        $this->send('driver','GET','wallet')->assertOk()->assertJsonCount(0,'data.entries');
        $this->assertSame(2000, $this->reconciliation()['float']);
        $this->assertSame(0, $this->reconciliation()['issues']);
        $this->assertSame(0, $this->reconciliation('driver', $this->agent->id)['float']);
        $this->send('agent','GET','wallet')->assertOk()->assertJsonPath('data.availableMinor',2000);
        $this->assertDatabaseCount('operator_entries',1);
    }

    public function test_percentage_quote_alone_cannot_clear_an_unpaid_booking(): void
    {
        $this->fund($this->terms('agent',['mode'=>'percentage','fee_bps'=>1250]),3000);
        $this->ready('agent');
        $this->action('agent','accept',1)->assertStatus(409);
        OnlineBookingRequest::create(['reference'=>'LOCAL-TEST','client_id'=>$this->shipment->client_id,
            'branch_id'=>$this->shipment->branch_id,'service'=>'local','pickup_address'=>'Depot','destination_address'=>'Customer',
            'recipient_name'=>'Recipient','recipient_phone'=>'0977000000','payload'=>[],'shipment_id'=>$this->shipment->id,
            'quoted_amount'=>'100.04','currency'=>'ZMW','submitted_at'=>now()]);
        $quote = $this->send('agent','GET','assignments')->assertOk()->json('data.items.0.floatQuote');
        $this->assertSame(1251,$quote['feeMinor']);
        $this->send('agent','POST',"assignments/$this->id/actions",['action'=>'accept','revision'=>1,'float'=>$quote])->assertStatus(409);
        $this->send('agent','GET','wallet')->assertJsonPath('data.availableMinor',3000)
            ->assertJsonPath('data.reservedMinor',0);
    }

    public function test_float_top_up_mismatch_cannot_create_credit(): void
    {
        $this->terms('agent',[]);
        $input = ['phone'=>'0977000000','amountMinor'=>2000,'requestId'=>(string) \Illuminate\Support\Str::uuid()];
        config(['lipila.enabled'=>false]);
        $this->send('agent','POST','wallet/purchases',$input)->assertStatus(503);
        config(['lipila.base_url'=>'https://api.lipila.dev','lipila.callback_url'=>'https://staging.newworldcargo.com/callback',
            'lipila.enabled'=>true,'lipila.secret_key'=>'fixture','lipila.webhook_secret'=>base64_encode(random_bytes(32))]);
        Http::fake(fn () => Http::response(['referenceId'=>'foreign','status'=>'Successful','amount'=>'20.00',
            'currency'=>'ZMW','type'=>'Collection']));
        $id = $this->send('agent','POST','wallet/purchases',$input)->assertOk()->json('data.id');
        $this->send('agent','POST',"wallet/purchases/$id/verify")->assertJsonPath('data.status','review');
        $this->assertSame(2000, (int) $this->reconciliation()['purchases']['review']->amount);
        $this->assertSame(0, $this->reconciliation()['float']);
        $this->send('agent','GET','wallet')->assertJsonPath('data.reviewPurchases.0.id',$id)
            ->assertJsonPath('data.purchasesEnabled',false)->assertJsonPath('data.pendingPurchase',null);
        if ($path = getenv('NWC_MOBILE_FIXTURES')) {
            file_put_contents($path.'.review', json_encode($this->send('agent', 'GET', 'wallet')->assertOk()->json('data'), JSON_THROW_ON_ERROR));
        }
        $this->send('driver','GET','wallet')->assertJsonCount(0,'data.reviewPurchases');
        $this->send('agent','POST','wallet/purchases',$input)->assertJsonPath('data.status','review');
        $this->send('agent','POST','wallet/purchases',['requestId'=>(string) \Illuminate\Support\Str::uuid()]+$input)->assertStatus(409);
        Http::assertSentCount(2);
        $this->assertDatabaseCount('operator_entries',0);
    }

    public function test_driver_float_shortfall_and_commission_are_scoped_to_the_current_grant(): void
    {
        DB::table('mobile_access_events')->where('user_id',$this->driver->id)->update(['engagement'=>'external']);
        $this->send('driver','GET','wallet')->assertJsonPath('data.reasonCode','TERMS_REVIEW');
        $this->send('driver','PUT','availability',['available'=>true,'revision'=>0])->assertStatus(409);
        $id = $this->terms('driver',['mode'=>'fixed','fee'=>400,'commission_bps'=>1250]);
        $this->fund($id,499);
        $this->send('driver','GET','wallet')->assertJsonPath('data.shortfallMinor',1)
            ->assertJsonPath('data.commissionBps',1250)->assertJsonPath('data.fixedCommissionMinor',0);
        $this->send('driver','PUT','availability',['available'=>true,'revision'=>0])->assertStatus(409);
        $this->fund($id,1);
        $this->ready('driver');
        DB::table('operator_terms')->where('id',$id)->update(['grant_id'=>app(MobileAccess::class)->version($this->agent,'agent')]);
        $this->send('driver','GET','dashboard')->assertJsonPath('data.availability.available',false)
            ->assertJsonPath('data.float.reasonCode','TERMS_REVIEW');
        $this->send('driver','GET','auth/me')->assertOk();
        $this->ready('agent');
    }

    public function test_float_external_without_approved_terms_blocks_work_but_not_login_or_wallet(): void
    {
        DB::table('mobile_access_events')->where('user_id',$this->agent->id)->update(['engagement'=>'external']);
        $this->send('agent','GET','wallet')->assertOk()->assertJsonPath('data.reasonCode','TERMS_REVIEW');
        $this->send('agent','PUT','availability',['available'=>true,'revision'=>0])->assertStatus(409);
        $this->action('agent','accept',1)->assertStatus(409);
        $this->send('agent','GET','auth/me')->assertOk();
        DB::table('mobile_access_events')->where('user_id',$this->driver->id)->update(['engagement'=>'internal']);
        $this->ready('driver');
    }
}
