<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Modules\Cargo\Services\Mobile\CollectionPlanner;
use Tests\TestCase;

class CollectionPlannerTest extends TestCase
{
    private string $dir;
    private array $round = ['office'=>'hub', 'visits'=>[['agent'=>'A'],['agent'=>'B']], 'travel_s'=>[[0,60,90],[60,0,60],[90,60,0]]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->detectEnvironment(fn () => 'staging');
        $this->dir = sys_get_temp_dir().'/planner-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        config(['nwc_matching.enabled'=>true, 'nwc_matching.credentials'=>$this->dir]);
        file_put_contents($this->dir.'/nwc_stage.json', json_encode(['tenant'=>'nwc_stage',
            'planner'=>str_repeat('a',64), 'fleet'=>str_repeat('b',64), 'roster'=>str_repeat('c',64)]));
    }

    protected function tearDown(): void
    {
        unlink($this->dir.'/nwc_stage.json');
        rmdir($this->dir);
        parent::tearDown();
    }

    private function enableRoadQuotes(): void
    {
        $path = $this->dir.'/nwc_stage.json';
        $client = json_decode(file_get_contents($path), true);
        $client['travel'] = str_repeat('d', 64);
        file_put_contents($path, json_encode($client));
        config(['nwc_routes.provider'=>'go', 'nwc_routes.google_fallback'=>false]);
    }

    public function test_go_quote_uses_a_read_principal_and_checks_units_and_invalid_results(): void
    {
        $this->enableRoadQuotes();
        $from = ['latitude'=>-15.41, 'longitude'=>28.29];
        $to = ['latitude'=>-15.42, 'longitude'=>28.30];
        $route = ['distance_m'=>1234.6,'seconds'=>123.4];
        Http::fakeSequence()->push($route)->push(['distance_m'=>0]+$route)
            ->push(['seconds'=>'123']+$route)->push(['code'=>'OFF_MAP'],422);
        $router = app(\Modules\CustomerPortalApi\Services\Pricing\RoadRouting::class);
        $this->assertSame(['meters'=>1235,'seconds'=>124,'source'=>'osm_road'], $router->local($from,$to));
        Http::assertSent(fn ($r) => $r->url()==='http://127.0.0.1:9087/v1/travel/route'
            && $r->hasHeader('Authorization','Bearer '.str_repeat('d',64)) && !$r->hasHeader('Idempotency-Key')
            && json_decode($r->body(),true)['from']['lat']===-15.41 && json_decode($r->body(),true)['to']['lon']===28.3 && json_decode($r->body(),true)['speed_kph']===30);
        foreach (range(1,3) as $_) {
            try { $router->local($from,$to); $this->fail('Invalid route priced'); }
            catch (\Modules\CustomerPortalApi\Services\Pricing\RoadRoutingUnavailable $e) { $this->assertSame('ROAD_ROUTING_UNAVAILABLE',$e->getMessage()); }
        }
        Http::assertSentCount(4);
    }

    public function test_google_fallback_only_for_approved_failures_and_never_a_disconnected_path(): void
    {
        $this->enableRoadQuotes();
        $file = $this->dir.'/test-key';
        file_put_contents($file,str_repeat('x',32));
        config(['nwc_routes.google_fallback'=>true,'nwc_routes.key_file'=>$file,'nwc_routes.socket'=>'']);
        Http::fakeSequence()->push(['code'=>'OFF_MAP'],422)
            ->push(['routes'=>[['distanceMeters'=>321,'duration'=>'12s']]])->push(['code'=>'NO_ROAD_PATH'],422);
        $a = ['latitude'=>-15.4, 'longitude'=>28.3];
        $b = ['latitude'=>-15.5, 'longitude'=>28.4];
        $router = app(\Modules\CustomerPortalApi\Services\Pricing\RoadRouting::class);
        try {
            $this->assertSame(['meters'=>321,'seconds'=>12], $router->local($a,$b));
            Http::assertSent(fn ($r) => $r->url()==='https://routes.googleapis.com/directions/v2:computeRoutes'
                && !$r->hasHeader('Authorization') && !$r->hasHeader('X-Tenant'));
            $this->expectException(\Modules\CustomerPortalApi\Services\Pricing\RoadRoutingUnavailable::class);
            $router->local($a,$b);
        } finally {
            unlink($file);
            Http::assertSentCount(3);
        }
    }

    public function test_go_road_ranking_requires_complete_road_mode_for_couriers_and_trucks(): void
    {
        config(['nwc_matching.road_demand'=>true,'nwc_matching.road_speed_kph'=>'25']);
        $ok = ['mode'=>'ROAD_ETA','search_complete'=>true,'state'=>'ranked','candidates'=>[['id'=>'first']]];
        Http::fakeSequence()->push($ok)->push($ok)->push(['mode'=>'NEAREST']+$ok)->push(['search_complete'=>false]+$ok);
        $p = new CollectionPlanner;
        $a = ['lat'=>-15.41,'lon'=>28.29];
        $b = ['lat'=>-15.42,'lon'=>28.30];
        $rank = fn () => $p->delivery('agent_1','ref',$a,$b,500);
        $this->assertSame(['first'],$rank());
        $truck = $p->truckPreview(['reference'=>'job','pickup'=>$a,'destination'=>$b,
            'scenario'=>'customer_customer','branch'=>1,'mass_g'=>700]);
        $this->assertSame('first',$truck[0]['recommended']);
        foreach (['ROAD_RANKING_REQUIRED','INCOMPLETE_SEARCH'] as $code) {
            try { $rank(); $this->fail('Unsafe ranking'); }
            catch (\RuntimeException $error) { $this->assertSame($code,$error->getMessage()); }
        }
        Http::assertNotSent(fn ($r) => json_decode($r->body(),true)['road_speed_kph'] !== 25);
    }

    public function test_delivery_only_returns_complete_rankings_and_never_reserves(): void
    {
        $complete = ['search_complete'=>true, 'state'=>'ranked','candidates'=>[['id'=>'first'],['id'=>'second']]];
        Http::fakeSequence()->push($complete)->push(['state'=>'NO_FEASIBLE_MATCH','search_complete'=>true])
            ->push(['search_complete'=>false]+$complete)->push(['state'=>'assigned']+$complete)
            ->push(['candidates'=>[['id'=>'../bad']]]+$complete)->push([],503);
        $planner = new CollectionPlanner;
        $point = ['lat'=>-15.38,'lon'=>28.31];
        $call = fn () => $planner->delivery('agent_1','booking',$point,$point,1000);
        $this->assertSame(['first','second'],$call());
        $this->assertSame([],$call());
        foreach (['INCOMPLETE_SEARCH','INVALID_ENGINE_RESPONSE','INVALID_ENGINE_RESPONSE','MATCHING_HTTP_ERROR'] as $code) {
            try { $call(); $this->fail('Bad plan accepted'); }
            catch (\RuntimeException $error) { $this->assertSame($code,$error->getMessage()); }
        }
        Http::assertSentCount(6);
        Http::assertNotSent(fn ($r) => $r->url() !== 'http://127.0.0.1:9087/v1/plans');
    }

    public function test_truck_preview_scopes_the_fleet_and_rejects_unsupported_manifests(): void
    {
        $planner = new CollectionPlanner;
        $pins = ['pickup'=>['lat'=>-15.31,'lon'=>28.25],'destination'=>['lat'=>-15.4,'lon'=>28.32]];
        $manifest = $pins + ['reference'=>'parcel','scenario'=>'customer_customer','branch'=>9,'mass_g'=>7000];
        Http::fake(fn () => Http::response(['state'=>'ranked','search_complete'=>true,'candidates'=>[['id'=>'T']]]));
        $this->assertSame('T',$planner->truckPreview($manifest)[0]['recommended']);
        Http::assertSent(function ($request) use ($pins) {
            $body = json_decode($request->body(),true);
            return $request->url() === 'http://127.0.0.1:9087/v1/plans' && $body['capability'] === 'truck_9'
                && $body['assignment_mode'] === 'employee_auto' && $body['profile'] === 'dispatch.delivery'
                && $body['pickup'] === $pins['pickup'] && $body['destination'] === $pins['destination']
                && $body['external_ref'] !== 'parcel';
        });
        foreach ([['scenario'=>'multi_customer'],['destination'=>['lat'=>100,'lon'=>28]],['phone'=>'private'],
            ['mass_g'=>0],['warehouse'=>$pins['pickup']],['branch'=>0]] as $bad) {
            try { $planner->truckPreview($bad+$manifest); $this->fail('Bad input accepted'); }
            catch (\InvalidArgumentException $e) { $this->assertNotEmpty($e->getMessage()); }
        }
        foreach ([fn () => $planner->beginLeg($manifest,'a'),
            fn () => $planner->legAction(str_repeat('b',32),'pickup',[],'b'),
            fn () => $planner->roundAction(str_repeat('b',32),'publish',[],'c')] as $call) {
            try { $call(); $this->fail('Scenario writer exposed'); }
            catch (\RuntimeException $e) { $this->assertSame('SCENARIO_WRITES_DISABLED',$e->getMessage()); }
        }
        Http::assertSentCount(1);
    }

    public function test_multi_stop_drafts_limit_size_validate_custody_order_and_redact_proofs(): void
    {
        $point = ['lat'=>-15.38,'lon'=>28.31];
        $stop = ['party'=>'sender','authority_ref'=>'signed','position'=>$point,'ready_at'=>'2030-01-01T10:00:00Z',
            'finish_by'=>'2030-01-01T11:00:00Z','service_s'=>60];
        $manifest = ['capability'=>'truck_9','depot'=>$point,'radius_m'=>500,'start_at'=>$stop['ready_at'],
            'finish_by'=>$stop['finish_by'],'travel_s'=>[[0,10,20],[10,0,10],[20,10,0]],
            'stops'=>[['id'=>'a']+$stop,['id'=>'b','party'=>'recipient']+$stop],
            'parcels'=>[['ref'=>'box','pickup'=>'a','delivery'=>'b','mass_g'=>7000,'volume_l'=>20,'clearance_mm'=>100,'helpers'=>1]]];
        $route = ['id'=>str_repeat('e',32),'state'=>'draft','version'=>1,'driver'=>'t','vehicle'=>'v',
            'multi'=>['capability'=>'truck_9'],'return_at'=>$stop['finish_by'],'sequence'=>[['agent'=>'a'],['agent'=>'b']],
            'itinerary'=>[['stop_id'=>'a','party'=>'sender','load'=>['box'],'unload'=>[],'after_g'=>7000,'after_l'=>20],
                ['stop_id'=>'b','party'=>'recipient','load'=>[],'unload'=>['box'],'after_g'=>0,'after_l'=>0]]];
        $bad = $route;
        $bad['itinerary'][0]['unload'] = ['box'];
        Http::fakeSequence()->push($route,201)->push($bad,201);
        $planner = new CollectionPlanner;
        $result = $planner->multiStop($manifest,'draft');
        $this->assertSame(['stop_id'=>'a','after_g'=>7000,'after_l'=>20],$result['itinerary'][0]);
        try { $planner->multiStop($manifest,'wrong'); $this->fail('Invalid order'); }
        catch (\RuntimeException $e) { $this->assertSame('INVALID_UNLOAD',$e->getMessage()); }
        try { $planner->multiStop($manifest,'publish',true); $this->fail('Exposed publisher'); }
        catch (\RuntimeException $e) { $this->assertSame('SCENARIO_WRITES_DISABLED',$e->getMessage()); }
        try { $planner->multiStop(['stops'=>array_fill(0,13,$stop)]+$manifest,'large'); $this->fail('Oversized'); }
        catch (\InvalidArgumentException $e) { $this->assertSame('SPLIT_REQUIRED',$e->getMessage()); }
        Http::assertSentCount(2);
    }

    public function test_google_matrix_reorders_directed_times_and_rejects_missing_pairs(): void
    {
        $manifest = ['depot'=>['lat'=>-15.35,'lon'=>28.3],'visits'=>[['position'=>['lat'=>-15.38,'lon'=>28.29]]]];
        $rows = [];
        foreach ([[1,0,'239.5s'],[0,0,'0s'],[1,1,'0s'],[0,1,'300s']] as [$i,$j,$d]) {
            $rows[] = ['originIndex'=>$i,'destinationIndex'=>$j,'duration'=>$d,'condition'=>'ROUTE_EXISTS','status'=>[]];
        }
        $file = $this->dir.'/test-key';
        file_put_contents($file,str_repeat('x',32));
        config(['nwc_routes.provider'=>'google','nwc_routes.key_file'=>$file,'nwc_routes.socket'=>'']);
        Http::fakeSequence()->push($rows)->push(array_slice($rows,1))->push([$rows[1],...array_slice($rows,1)])
            ->push([['condition'=>'ROUTE_NOT_FOUND']+$rows[0],...array_slice($rows,1)]);
        try {
            $planner = new CollectionPlanner;
            $this->assertSame(['travel_s'=>[[0,300],[240,0]]],$planner->travelTimes($manifest));
            foreach (range(1,3) as $_) {
                try { $planner->travelTimes($manifest); $this->fail('Bad matrix accepted'); }
                catch (\Modules\CustomerPortalApi\Services\Pricing\RoadRoutingUnavailable $e) {
                    $this->assertSame('ROAD_ROUTING_UNAVAILABLE',$e->getMessage());
                }
            }
        } finally { unlink($file); }
    }

    public function test_staging_only_with_no_tenant_fallback(): void
    {
        Http::fake();
        foreach (['production','staging'] as $environment) {
            $this->app->detectEnvironment(fn () => $environment);
            try {
                new CollectionPlanner($environment === 'staging');
                $this->fail('Planner should be unavailable');
            } catch (\RuntimeException $e) {
                $this->assertSame($environment === 'staging' ? 'MATCHING_NOT_CONFIGURED' : 'MATCHING_DISABLED', $e->getMessage());
            }
        }
        Http::assertNothingSent();
    }

    public function test_readiness_checks_tenant_read_access_without_creating_data(): void
    {
        Http::fakeSequence()->push(['ready'=>true])->push(['code'=>'NOT_FOUND'],404)
            ->push(['ready'=>true])->push(['code'=>'UNAUTHORIZED'],401);
        $planner = new CollectionPlanner;
        $this->assertSame(['ready'=>true,'tenant'=>'nwc_stage'], $planner->ready());
        try {
            $planner->ready();
            $this->fail('Invalid credentials must fail readiness');
        } catch (\RuntimeException $e) {
            $this->assertSame(401, $e->getCode());
        }
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public function test_draft_preserves_go_order_and_redacts_raw_manifest(): void
    {
        $route = ['id'=>str_repeat('d',32), 'office'=>'hub', 'version'=>1, 'state'=>'draft',
            'visits'=>[['release_ref'=>'private']], 'sequence'=>[['agent'=>'B'],['agent'=>'A']],
            'return_at'=>'2030-01-01T10:00:00Z','driver'=>'T1','vehicle'=>'V1'];
        $reply = $route;
        $reply['sequence'][0]['position'] = ['lat'=>1,'lon'=>2];
        Http::fake(fn () => Http::response($reply,201));
        $draft = (new CollectionPlanner)->plan($this->round, 'round-1');
        $this->assertSame($route['sequence'], $draft['sequence']);
        $this->assertArrayNotHasKey('visits', $draft);
        Http::assertSent(fn ($r) => $r->url() === 'http://127.0.0.1:9087/v1/routes'
            && $r->hasHeader('Idempotency-Key','round-1') && $r->hasHeader('X-Tenant','nwc_stage')
            && $r->hasHeader('Authorization','Bearer '.str_repeat('a',64)) && json_decode($r->body(),true) === $this->round);
    }

    public function test_refuses_untrusted_inputs_and_contacts_before_http(): void
    {
        Http::fake();
        $planner = new CollectionPlanner;
        $bad = $this->round;
        $bad['visits'][0]['phone'] = 'private';
        foreach ([fn () => $planner->plan($bad, 'x'), fn () => $planner->plan($this->round, ''),
                  fn () => $planner->route('../metrics'), fn () => $planner->observe([], 'a')] as $call) {
            try { $call(); $this->fail('Input should be rejected'); }
            catch (\InvalidArgumentException $e) { $this->assertNotEmpty($e->getMessage()); }
        }
        Http::assertNothingSent();
    }

    public function test_overload_conflict_and_invalid_replies_do_not_trigger_fallback_writes(): void
    {
        Http::fakeSequence()->push(['code'=>'KEY_CONFLICT'],409)->push([],429)->push([],503)
            ->push([],302)->push(['state'=>'draft','office'=>'hub'],201);
        $planner = new CollectionPlanner;
        foreach ([409,429,503,302,0] as $status) {
            try { $planner->plan($this->round, 'same'); $this->fail('Unexpected success'); }
            catch (\RuntimeException $e) { $this->assertSame($status, $e->getCode()); }
        }
        Http::assertSentCount(5);
    }

    public function test_fleet_preview_partitions_orders_without_publication(): void
    {
        $pin = ['lat'=>-15.40, 'lon'=>28.28];
        $window = ['ready_at'=>'2027-01-02T08:00:00+02:00','finish_by'=>'2027-01-02T12:00:00+02:00'];
        $batch = ['capability'=>'truck_9','depot'=>$pin,'radius_m'=>5000,'speed_kph'=>24,
            'start_at'=>$window['ready_at'],'finish_by'=>$window['finish_by'],'max_trucks'=>2,
            'stops'=>array_map(fn ($id) => $window + ['id'=>$id,'party'=>'party'.$id,'position'=>$pin,
                'service_s'=>60,'authority_ref'=>'proof'.$id], ['A','B','C']),
            'orders'=>array_map(fn ($id) => ['ref'=>'parcel'.$id,'pickup'=>$id,'delivery'=>'C',
                'mass_g'=>300000,'volume_l'=>600,'helpers'=>1,'clearance_mm'=>400,'priority'=>2], ['A','B'])];
        $routes = array_map(fn ($id) => ['driver'=>'driver'.$id,'vehicle'=>'truck'.$id,'orders'=>['parcel'.$id],
            'stop_ids'=>[$id,'C'],'finish_at'=>$window['finish_by'],'ignored'=>'private'], ['A','B']);
        $ok = ['state'=>'preview','planned'=>2,'assigned'=>0,'routes'=>$routes,'unassigned'=>[]];
        $partial = ['planned'=>1,'routes'=>[$routes[0]],'unassigned'=>[['ref'=>'parcelB','reason'=>'TRUCK_LIMIT']]] + $ok;
        $sequence = Http::fakeSequence()->push($ok)->push($partial);
        $roadReasons = ['OFF_MAP','AMBIGUOUS_ROAD','NO_ROAD_PATH'];
        foreach ([...$roadReasons,'SEARCH_LIMIT_REACHED'] as $reason) {
            $sequence->push(['unassigned'=>[['ref'=>'parcelB','reason'=>$reason]]] + $partial);
        }
        foreach ([
            ['state'=>'published'], ['assigned'=>2], ['planned'=>1], ['routes'=>[$routes[0]]],
            ['routes'=>[$routes[0],['vehicle'=>'truckA']+$routes[1]]],
            ['routes'=>[$routes[0],['orders'=>['parcelA']]+$routes[1]]],
            ['routes'=>[$routes[0],['stop_ids'=>['C','B']]+$routes[1]]],
        ] as $invalid) $sequence->push($invalid + $ok);

        $planner = new CollectionPlanner;
        $result = $planner->fleetPreview($batch,'test1');
        $this->assertSame(2,$result['planned']);
        $this->assertArrayNotHasKey('ignored',$result['routes'][0]);
        Http::assertNotSent(fn ($r) => isset(json_decode($r->body(),true)['road_routing']));
        config(['nwc_matching.road_fleet'=>true]);
        $this->assertSame($partial['unassigned'],$planner->fleetPreview($batch,'test2')['unassigned']);
        Http::assertSent(fn ($r) => (json_decode($r->body(),true)['road_routing'] ?? null) === true);
        foreach ($roadReasons as $reason) {
            $this->assertSame($reason,$planner->fleetPreview($batch,'test_'.$reason)['unassigned'][0]['reason']);
        }
        foreach (range(3,10) as $i) {
            try { $planner->fleetPreview($batch,'test'.$i); $this->fail('Invalid fleet result'); }
            catch (\RuntimeException $error) { $this->assertSame('INVALID_FLEET_PREVIEW',$error->getMessage()); }
        }
        foreach ([['use_idle'=>true],['orders'=>array_fill(0,513,$batch['orders'][0])],
            ['orders'=>[$batch['orders'][0],$batch['orders'][0]]],['capability'=>'agent_9'],
            ['legs'=>[['from'=>'','to'=>'unknown','seconds'=>90]]],['speed_kph'=>0],['radius_m'=>10001]] as $invalid) {
            try { $planner->fleetPreview($invalid + $batch,'bad'); $this->fail('Invalid fleet input'); }
            catch (\InvalidArgumentException $error) { $this->assertNotEmpty($error->getMessage()); }
        }
        Http::assertSentCount(13);
        Http::assertNotSent(fn ($r) => $r->url() !== 'http://127.0.0.1:9087/v1/routes/fleet/plan'
            || !$r->hasHeader('X-Tenant','nwc_stage') || !$r->hasHeader('Authorization','Bearer '.str_repeat('a',64)));
    }

    public function test_delay_proposals_keep_the_active_sequence_and_hide_positions(): void
    {
        $id = str_repeat('f', 32);
        $gps = ['stop_id'=>'A', 'delay_s'=>180, 'next_leg_s'=>300];
        $route = ['id'=>$id, 'version'=>2, 'state'=>'active', 'driver'=>'T1', 'vehicle'=>'V1',
            'return_at'=>'2030-01-01T10:00:00Z', 'sequence'=>[['agent'=>'A'],['agent'=>'B'],['agent'=>'C']],
            'pending'=>['sequence'=>[['agent'=>'A'],['agent'=>'C'],['agent'=>'B']],
                'return_at'=>'2030-01-01T10:03:00Z', 'position'=>['lat'=>1,'lon'=>2],
                'gps_delay'=>$gps + ['position'=>['lat'=>1], 'evidence_ref'=>'private']]];
        Http::fake(fn () => Http::response($route));
        $result = (new CollectionPlanner)->route($id);
        $this->assertSame($route['sequence'], $result['sequence']);
        $this->assertSame($route['pending']['sequence'], $result['pending']['sequence']);
        $this->assertSame($gps, $result['pending']['gps_delay']);
        $this->assertArrayNotHasKey('position', $result['pending']);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }
}
