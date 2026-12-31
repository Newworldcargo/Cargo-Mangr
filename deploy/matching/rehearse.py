"""Run from the Laravel directory. Uses only the isolated Go rehearsal tenant."""
import json
import secrets
import subprocess
from datetime import datetime, timedelta, timezone

run = secrets.token_hex(8)
now = datetime.now(timezone.utc).replace(microsecond=0)


def at(seconds):
    return (now + timedelta(seconds=seconds)).isoformat()


def command(action, payload=None, key=None, identifier=None, status=0):
    args = ['php8.3', 'artisan', 'nwc:matching', action, '--rehearsal', '--no-ansi']
    if key:
        args.append('--key=' + run + key)
    if identifier:
        args.append('--id=' + identifier)
    process = subprocess.run(args, input=json.dumps(payload) if payload else '', capture_output=True,
                             text=True, timeout=15)
    if process.returncode != status:
        raise SystemExit(f'FAIL {action} expected exit {status}, received {process.returncode}')
    return process.stdout.strip() if status == 1 else json.loads(process.stdout)


def check(valid, label):
    if not valid:
        raise SystemExit('FAIL ' + label)
    print('PASS ' + label)


def visit(agent, deadline, lat):
    return dict(agent=agent, position=dict(lat=lat, lon=28.3), ready_at=at(300),
                finish_by=at(deadline), service_s=120, release_ref=run + agent,
                parcels=[dict(ref=agent + run, mass_g=5000, volume_l=15, clearance_mm=300, helpers=1)])


check(command('ready') == dict(ready=True, tenant='nwc_rehearsal'), 'isolated tenant')
depot = dict(lat=-15.4, lon=28.3)
route = dict(office='hub', depot=depot, radius_m=100, start_at=at(300), return_by=at(3900),
             travel_s=[[0,120,240],[120,0,120],[240,120,0]],
             visits=[visit('A',3000,-15.401),visit('B',720,-15.402)])
driver = 'driver_' + run
vehicle = 'truck_' + run
truck = dict(id=driver, vehicle=vehicle, position=depot, observed_at=at(-1),
             capacity_g=12000, online=True, verified=True, capability='nwc_truck')
# The deliberately oversized job must not gain a recommendation.
blocked = json.loads(json.dumps(route))
blocked['visits'][0]['parcels'][0]['mass_g'] = 99999999
check(command('observe', [truck], 'frame')['accepted'] == 1, 'truck observation')
shift = dict(rider=driver, vehicle=vehicle, version=0, until=at(7200), evidence_ref=run,
             equipment=dict(volume_l=100, aperture_mm=500, helpers=2))
try:
    check(command('shift', shift, 'duty')['version'] == 1, 'equipment and duty approval')
    check(command('roster', identifier=driver)['version'] == 1, 'read approved shift')
    check(command('plan', blocked, 'heavy', status=2)['reason']=='NO_SUITABLE_TRUCK', 'capacity rejection')
    draft = command('plan', route, 'draft')
    check(draft['state']=='draft' and draft['driver']==driver and draft['vehicle']==vehicle
          and [s['agent'] for s in draft['sequence']]==['B','A'], 'Go selects truck and urgent stop first')
    check(command('plan', route, 'draft') == draft, 'identical replay')
    check(command('plan', blocked, 'draft', status=1)=='KEY_CONFLICT', 'changed replay rejected')
    check(command('route', identifier=draft['id']) == draft, 'read back persisted draft')
finally:
    shift.update(version=1, until=None)
    check(command('shift', shift, 'end')['version']==2, 'close rehearsal shift')

# Exercise the deployed Laravel client, using only the rehearsal fleet.
preview = r"""
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$go = new Modules\Cargo\Services\Mobile\CollectionPlanner(true);
$hub = ['lat'=>-15.387,'lon'=>28.31];
$legs = [
    ['agent', ['lat'=>-15.3665,'lon'=>28.3206], $hub],
    ['driver', $hub, ['lat'=>-15.4162,'lon'=>28.3074]],
];
foreach ($legs as [$role,$from,$to]) {
    $id = bin2hex(random_bytes(12));
    $scope = $role.'_'.random_int(10000000,99999999);
    $go->courier($id,'vehicle_'.$id,$scope,5000,$from,gmdate('Y-m-d\TH:i:s\Z',time()-1));
    if ($go->delivery($scope,$id,$from,$to,4000) !== [$id]) exit(1);
    if ($go->delivery($scope,'heavy_'.$id,$from,$to,6000) !== []) exit(2);
}
echo 'ok';
"""
probe = subprocess.run(['php8.3', '-r', preview], text=True, capture_output=True, timeout=30)
check(probe.returncode == 0 and probe.stdout.strip() == 'ok', 'dispatch.delivery pickup, delivery and load limits')
