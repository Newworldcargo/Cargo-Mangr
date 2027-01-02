#!/usr/bin/env python3
"""From the staging Laravel root run python3 scripts/staging-auth.py for read-only checks.
No git, migrations, account creation or production calls. Only --otp-reset changes a test password.
Only for a directly exposed staging Nginx with a dedicated Basic auth map.
"""
import argparse, datetime, http.client, ipaddress, json, os, re, ssl, subprocess, sys, time
from pathlib import Path

HOST = 'staging.newworldcargo.com'
BASE = '/api/v1/'
APP = Path(__file__).resolve().parents[1]
ROOT = Path('/srv/nwc-staging')
BEGIN = '# BEGIN NWC staging auth tests'
END = '# END NWC staging auth tests'
MAP = re.compile(r'(?m)^[ \t]*map\s+"?\$request_method:\$request_uri"?\s+(\$[\w]+)\s*\{[^{}]*?\}', re.S)
CUSTOMER = ['login','register','verify','verify/resend','password/forgot','password/reset','password/change','logout']
ROLES = ('agent','driver')

class Stop(Exception):
    pass

def require(condition, message):
    if not condition:
        raise Stop(message)

def run(*cmd, body=None, must=True):
    if cmd[0]=='php' and Path('/usr/bin/php8.3').exists():
        cmd=('/usr/bin/php8.3', *cmd[1:])
    p = subprocess.run(cmd, input=body, capture_output=True, text=True, timeout=100)
    if must:
        require(p.returncode == 0, 'Command failed: '+cmd[0]+' '+cmd[1])
    return p

def root(*cmd, **kwargs):
    return run(*([] if os.geteuid()==0 else ['sudo','-n']), *cmd, **kwargs)

def render(source, address):
    ip = ipaddress.ip_address(address) if address else None
    require(ip is None or (ip.is_global and not ip.is_multicast), 'Use a single public tester IP.')
    clean = re.sub(r'(?ms)^# BEGIN NWC staging auth tests\n.*?^# END NWC staging auth tests\n', '', source)
    matches = [m for m in MAP.finditer(clean) if re.search(r'default\s+["\']NWC Staging["\']\s*;', m[0])]
    require(len(matches)==1, 'Expected one dedicated NWC Staging method/URI map.')
    m = matches[0]
    var = m[1]
    require('stag' in var.lower(), 'Auth map must have a staging-specific variable name.')
    require('nwc_staging_extra' not in clean and 'nwc_staging_customer_gate' not in clean,
            'Conflicting Nginx variable. Stopping.')
    # Restrict new exceptions to this hostname, including after internal redirects.
    geo = ('geo $nwc_staging_customer_gate {\n    default "NWC Staging";\n'
           '    127.0.0.1 off;\n    ::1 off;\n    '+str(ip)+' off;\n}\n')
    if not ip:
        require('default $nwc_staging_extra;' not in source and BEGIN in source and
                '$nwc_staging_customer_gate' not in source,
                'Supply --tester-ip for a new or IP-restricted installation.')
        geo = ''
    # Fixed-width UUID without braces in the unquoted Nginx map expression.
    file_id = '-'.join('[0-9a-f]' * width for width in (8, 4, 4, 4, 12))
    rules = (BEGIN+'\n'+geo+'map "$host:$request_method:$request_uri" $nwc_staging_extra {\n'
             '    default "NWC Staging";\n'
             r'    ~^staging\.newworldcargo\.com:POST:/api/v1/mobile/(agent|driver)/onboarding/(session|documents|email/(send|check)|phone/(send|check))(?:\?.*)?$ off;'+'\n'
             r'    ~^staging\.newworldcargo\.com:(GET|PUT):/api/v1/mobile/(agent|driver)/onboarding/application(?:\?.*)?$ off;'+'\n'
             r'    ~^staging\.newworldcargo\.com:DELETE:/api/v1/mobile/(agent|driver)/onboarding/(session|documents)(?:\?.*)?$ off;'+'\n'
             r'    ~^staging\.newworldcargo\.com:POST:/api/v1/mobile/(agent|driver)/auth/password/(forgot|reset)(?:\?.*)?$ off;'+'\n'
             r'    ~^staging\.newworldcargo\.com:POST:/api/v1/mobile/(agent|driver)/realtime/token$ off;'+'\n'
             r'    ~^staging\.newworldcargo\.com:POST:/api/v1/mobile/customer/realtime/token$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:POST:/api/v1/mobile/(agent|driver)/assignments/[1-9][0-9]*/location/live/(start|renew|update|end)$ off;'+'\n'
             r'    ~^staging\.newworldcargo\.com:POST:/api/v1/mobile/customer/assignments/[1-9][0-9]*/location/live/(watch|snapshot|unwatch)$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:GET:/api/v1/mobile/(agent|driver)/current-stop$ off;'+'\n'
             r'    ~^staging\.newworldcargo\.com:POST:/api/v1/mobile/(agent|driver)/current-stop/(start|end)$ off;'+'\n'
             r'    ~^staging\.newworldcargo\.com:POST:/api/v1/mobile/(agent|driver)/assignments/[1-9][0-9]*/location/reply$ off;'+'\n'
             r'    ~^staging\.newworldcargo\.com:POST:/api/v1/mobile/customer/assignments/[1-9][0-9]*/location/(request|read)$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:GET:/api/v1/mobile/(agent|driver)/(dashboard|assignments|activity|wallet)(?:\?.*)?$ off;'+'\n'
             r'    ~^staging\.newworldcargo\.com:GET:/api/v1/mobile/driver/deliveries/[1-9][0-9]*(?:\?.*)?$ off;'+'\n'
             r'    ~^staging\.newworldcargo\.com:POST:/api/v1/mobile/(agent|driver)/wallet/purchases(?:/[a-f0-9-]+/verify)?$ off;'+'\n'
             r'    ~^staging\.newworldcargo\.com:PUT:/api/v1/mobile/(agent|driver)/availability$ off;'+'\n'
             r'    ~^staging\.newworldcargo\.com:GET:/api/v1/mobile/(agent|driver)/matching/capability$ off;'+'\n'
             r'    ~^staging\.newworldcargo\.com:POST:/api/v1/mobile/(agent|driver)/matching/consent/(start|end)$ off;'+'\n'
             r'    ~^staging\.newworldcargo\.com:POST:/api/v1/mobile/(agent|driver)/matching/check-in$ off;'+'\n'
             r'    ~^staging\.newworldcargo\.com:POST:/api/v1/mobile/(agent|driver)/activity/read$ off;'+'\n'
             r'    ~^staging\.newworldcargo\.com:GET:/api/v1/mobile/(agent|driver)/conversations(?:/[1-9][0-9]*)?(?:\?(?:after|before)=[0-9]+)?$ off;'+'\n'
             r'    ~^staging\.newworldcargo\.com:POST:/api/v1/mobile/(agent|driver)/conversations/[1-9][0-9]*(?:/read)?$ off;'+'\n'
             r'    ~^staging\.newworldcargo\.com:GET:/api/v1/mobile/customer/conversations(?:/[1-9][0-9]*)?(?:\?(?:after|before)=[0-9]+)?$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:POST:/api/v1/mobile/customer/conversations/[1-9][0-9]*(?:/read)?$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:POST:/api/v1/mobile/(agent|driver)/assignments/[1-9][0-9]*/(actions|scan|incidents)$ off;'+'\n'
             r'    ~^staging\.newworldcargo\.com:GET:/api/v1/mobile/customer/dashboard$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:GET:/api/v1/mobile/customer/assignments/[1-9][0-9]*/confirmation\?revision=[1-9][0-9]*$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:POST:/api/v1/mobile/customer/assignments/[1-9][0-9]*/confirm$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:GET:/api/v1/payments/invoices/[1-9][0-9]*/requests/'+file_id+r'$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:GET:/api/v1/payments/invoices/[1-9][0-9]*/(intent|checkout)(?:\?.*)?$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:GET:/api/v1/payments/intents/[a-fA-F0-9-]+(?:\?.*)?$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:POST:/api/v1/payments/lipila/webhook$ off;'+'\n'
             r'    ~^staging\.newworldcargo\.com:POST:/api/v1/payments/intents(?:\?.*)?$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:GET:/api/v1/invoices/[1-9][0-9]*/receipt-document(?:\?.*)?$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:(GET|POST):/api/v1/payment-methods$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:PATCH:/api/v1/payment-methods/[1-9][0-9]*/default$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:DELETE:/api/v1/payment-methods/[1-9][0-9]*$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:GET:/api/v1/wallet(/transactions)?(?:\?.*)?$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:GET:/api/v1/(bookings|shipments|invoices)(/[1-9][0-9]*)?(?:\?.*)?$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:GET:/api/v1/(support/cases|returns)(/[1-9][0-9]*)?(?:\?.*)?$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:GET:/api/v1/pickups/current(?:\?.*)?$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:POST:/api/v1/(support/cases|support/cases/[1-9][0-9]*/evidence|returns|(returns|pickups)/[1-9][0-9]*/cancel|shipments/[1-9][0-9]*/actions)$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:POST:/api/v1/files/upload-intents$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:PUT:/api/v1/files/'+file_id+r'/content$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:POST:/api/v1/files/'+file_id+r'/complete$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:GET:/api/v1/(notifications|notifications/preferences|profile|shipment-drafts|saved-places|recipients|reference-data)(?:\?.*)?$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:GET:/api/v1/shipments/[1-9][0-9]*/payments$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:GET:/api/v1/shipments/[1-9][0-9]*/proof-of-delivery(-document)?$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:PATCH:/api/v1/notifications/[a-fA-F0-9-]+/read$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:POST:/api/v1/notifications/read-all$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:POST:/api/v1/(bookings/quote|shipment-drafts|shipment-drafts/[1-9][0-9]*/submit)$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:POST:/api/v1/bookings/[1-9][0-9]*/(cancel|cancellation-feedback)$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:(GET|PUT):/api/v1/shipment-drafts/[1-9][0-9]*$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:GET:/api/v1/shipment-drafts/[1-9][0-9]*/submission$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:GET:/api/v1/shipment-drafts/requests/'+file_id.replace('a-f', 'a-fA-F')+r'$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:DELETE:/api/v1/shipment-drafts/[1-9][0-9]*$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:GET:/api/v1/session(?:\?.*)?$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:POST:/api/v1/auth/('+'|'.join(CUSTOMER)+r')(?:\?.*)?$ $nwc_staging_customer_gate;'+'\n'
             '}\n'+END+'\n')
    if not ip:
        rules = rules.replace('$nwc_staging_customer_gate;', 'off;')
    block = m[0]
    block = re.sub(r'default\s+["\']NWC Staging["\']\s*;', 'default $nwc_staging_extra;', block)
    rendered = clean[:m.start()]+rules+block+clean[m.end():]
    # The host default permits large administrative imports. Limit Customer uploads separately.
    anchor = '    location / { try_files $uri $uri/ /index.php?$query_string; }'
    if anchor in rendered and 'location /api/v1/files/' not in rendered:
        require(rendered.count(anchor) == 1, 'Expected one staging Laravel front controller.')
        limits = '''    location /api/v1/files/ {
        client_max_body_size 32k;
        try_files $uri /index.php?$query_string;
    }
    location ~ ^/api/v1/files/[0-9a-f-]+/content$ {
        client_max_body_size 20m;
        try_files $uri /index.php?$query_string;
    }
'''
        rendered = rendered.replace(anchor, limits + anchor)
    return rendered, var

def original(source):
    # Normalise a previous managed deployment for reconfiguration or IP rotation.
    if BEGIN in source:
        require(source.count(BEGIN)==source.count(END)==source.count('default $nwc_staging_extra;')==1,
                'Unexpected managed block. Review staging map manually.')
        source = source.replace('default $nwc_staging_extra;', 'default "NWC Staging";')
    return source

def locate():
    dump = root('nginx','-T').stdout
    require(not re.search(r'(?m)^\s*server_name\s+[^;]*?(?<![\w.-])(?:api\.|admin\.|www\.|\*\.)?newworldcargo\.com(?=[;\s])',dump),
            'Production virtual host in this Nginx instance. No reload permitted.')
    entries = re.split(r'(?m)^# configuration file (.+):\n', dump)
    candidates = []
    for name, text in zip(entries[1::2], entries[2::2]):
        for m in MAP.finditer(original(text)):
            if 'NWC Staging' in m[0]:
                candidates.append((Path(name).resolve(),m[1]))
    require(len(candidates)==1, 'No unique active NWC Staging method/URI map. No edits made.')
    path, var = candidates[0]
    require(Path('/etc/nginx') in path.parents and path.is_file(), 'Unexpected map path.')
    uses = re.findall(r'(?m)^\s*auth_basic\s+'+re.escape(var)+r'\s*;', dump)
    require(len(uses)==1 and re.search(r'(?m)^\s*server_name\s+staging\.newworldcargo\.com\s*;',dump),
            'Expected dedicated staging server and exactly one auth map consumer.')
    return path, root('cat',str(path)).stdout

def preflight():
    require(sys.version_info >= (3,9), 'Python 3.9 or later required.')
    require(ROOT in APP.parents and Path.cwd().resolve()==APP, 'Run in the staging Laravel root under /srv/nwc-staging.')
    require((APP/'.env').resolve().is_relative_to(ROOT), 'Environment outside staging.')
    check = r"""
require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!$app->environment('staging') || rtrim(config('app.url'),'/')!=='https://staging.newworldcargo.com'
    || config('app.debug') || !in_array((config('mail.driver') ?? config('mail.default')),['log','array'],true)
    || in_array(config('cache.default'),['array','null'],true)) exit(1);
foreach (['users','drivers','customer_portal_bff_sessions','staging_mobile_grants','mobile_access_events','mobile_applications'] as $name)
    if (!Illuminate\Support\Facades\Schema::hasTable($name)) exit(2);
echo 'SAFE';
"""
    result = run('php','-r',check,must=False)
    if result.returncode==2:
        migration_report()
    require(result.returncode==0 and result.stdout.endswith('SAFE'),
            'Check staging APP_ENV, HTTPS APP_URL, debug off, log/array mail, persistent cache and session tables.')
    print('PASS staging environment. Confirm the isolated DB and cache before applying.')
    migration_report()


def enrolled_user(user_id, roles):
    # The subprocess pipe is private. Never print its output, even on failure.
    check = r"""
use Modules\CustomerPortalApi\Services\Portal\StagingOtp;
use Modules\CustomerPortalApi\Services\Portal\PortalCustomerAccess;
use Modules\CustomerPortalApi\Services\Portal\PortalAccountIdentifier;
use Modules\Users\Services\MobileAccess;
require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!$app->environment('staging')) exit(1);
$ids=array_keys(config('mobile_staging.otp_users', []));
$input=trim(stream_get_contents(STDIN));
if ($input==='' && count($ids)!==1) exit(2);
$id=$input==='' ? $ids[0] : $input;
$owner=App\Models\User::find($id);
if (!$owner || !$owner->verified ||
    app(PortalAccountIdentifier::class)->find($owner->email)?->id !== $owner->id) exit(3);
$profile=Modules\CustomerPortalApi\Models\StagingCustomerCredential::resolve($owner);
$u=$profile ?? $owner;
if (!StagingOtp::approved($u)) exit(3);
$access=app(MobileAccess::class);
$result=['uid'=>(string)$u->id,'email'=>$u->email,'profile'=>(bool)$profile,
    'initialized'=>(bool)$u->password,
    'customer'=>StagingOtp::customer($u) && app(PortalCustomerAccess::class)->canAccess($owner)];
foreach (['agent','driver'] as $role) {
    $result[$role]=!$profile && ($access->version($owner,$role) ?? 0)>0;
}
try {
    StagingOtp::settings();
    $result['smtp']=class_exists('Swift_SmtpTransport');
} catch (Throwable $e) { $result['smtp']=false; }
// Exercise the challenge with the enrolled identity, isolated cache and no delivery.
config(['cache.default'=>'array']);
$challenge = new class extends Modules\CustomerPortalApi\Services\Portal\PortalPasswordChallenge {
    public $sent = [];
    protected function sendStaging(App\Models\User $user, string $code): void { $this->sent[] = $code; }
    protected function sendProfile(Modules\CustomerPortalApi\Models\StagingCustomerCredential $user, string $code): void { $this->sent[] = $code; }
};
$challenge->send($u);
$challenge->send($u);
if (count($challenge->sent)!==1) exit(4);
$code=$challenge->sent[0];
$admin=clone $owner;
$admin->role=1;
$changed=clone $u;
$changed->email='changed@example.invalid';
if ($challenge->consume($admin,$code) || $challenge->consume($changed,$code) ||
    !preg_match('/^[0-9]{6}$/D',$code) || $challenge->consume($u,'000000') ||
    !$challenge->consume($u,$code) || $challenge->consume($u,$code)) exit(4);
echo json_encode($result, JSON_THROW_ON_ERROR);
"""
    result=run('php','-r',check,body=str(user_id or ''),must=False)
    require(result.returncode!=2, 'Specify --user-id for one enrolled staging login.')
    require(result.returncode!=3, 'Expected a unique verified login matching the enrolled ID and email.')
    require(result.returncode==0, 'Database or in-memory OTP check failed.')
    account=json.loads(result.stdout)
    print('PASS enrolled staging identity and unique login email')
    print('PASS in-memory OTP resend limit, wrong code, identity binding and single use')
    for role in roles:
        require(account[role], role+' access is missing, inactive or using a legacy fixture grant.')
        print('PASS '+role+' database access')
    require(account['smtp'], 'Check dedicated staging OTP SMTP settings.')
    print('PASS staging SMTP configuration (no message sent)')
    return account

def migration_report():
    p=run('php','scripts/mobile-auth-smoke.php','--migrations-only',must=False)
    for line in p.stdout.splitlines():
        if line.startswith(('PENDING ','PASS Registered','FAIL Registered','FAIL Migration')): print(line)
    require(p.returncode==0, 'Review migration status first. No migrations were applied.')

def request(path, body=None, token=None, csrf=None, browser=False, method=None):
    # Connect only to the local TLS virtual host. Never follow redirects.
    import socket
    conn = http.client.HTTPSConnection(HOST,timeout=15,context=ssl.create_default_context())
    conn._create_connection = lambda addr,*args,**kw: socket.create_connection(('127.0.0.1',443),timeout=15)
    headers={'X-NWC-Mobile-Client':'1','Accept':'application/json','Content-Type':'application/json'}
    if browser: headers={'Accept':'text/html'}
    if token: headers['Authorization']='Bearer '+token
    if csrf: headers['X-CSRF-Token']=csrf
    try:
        conn.request(method or ('GET' if body is None else 'POST'),path,None if body is None else json.dumps(body),headers)
        r=conn.getresponse()
        raw=r.read(65536)
        if browser:
            return r.status, (r.getheader('Location',''), b'type="password"' in raw), r.getheader('WWW-Authenticate','')
        is_json='application/json' in r.getheader('Content-Type','')
        return r.status, json.loads(raw) if is_json and raw else None, r.getheader('WWW-Authenticate','')
    finally:
        conn.close()

def probe_browser():
    status,_,challenge=request('/',browser=True)
    if status==401 and 'NWC Staging' in challenge:
        status,_,challenge=request('/admin',browser=True)
        require(status==401 and 'NWC Staging' in challenge,'Expected legacy admin challenge')
        return
    for path in ('/','/admin','/admin/dashboard','/en/admin/dashboard'):
        status,(location,_),challenge=request(path,browser=True)
        require(status==302 and not challenge and location in ('https://'+HOST+'/admin/login',
                'https://'+HOST+'/en/admin/login'), 'Expected Laravel login redirect on '+path)
    status,(_,form),challenge=request('/en/admin/login',browser=True)
    require(status==200 and form and not challenge,'Expected admin sign-in form')
    status,_,challenge=request('/livewire/livewire.js?id=staging-check',browser=True)
    require(status==200 and not challenge,'Expected dashboard Livewire script without Basic Auth')

def probe():
    probe_browser()
    print('PASS Browser sign-in and protected admin access')
    for path in (BASE+'readyz',BASE+'auth/login'):
        status,_,challenge=request(path)
        require(status==401 and 'NWC Staging' in challenge, 'Expected Basic protection on GET '+path)
    print('PASS Basic protection on readiness and wrong method')
    status,_,challenge=request(BASE+'mobile/dispatch/assignments/1/location/request',{})
    require(status==401 and 'NWC Staging' in challenge, 'Expected Basic protection on dispatch location')
    print('PASS Basic protection on dispatch location')
    status,_,challenge=request(BASE+'mobile/dispatch/assignments/1/location/live/watch',{})
    require(status==401 and 'NWC Staging' in challenge, 'Expected Basic protection on live dispatch')
    file_id='00000000-0000-4000-8000-000000000001'
    for verb,suffix in [('POST','upload-intents'), ('PUT',file_id+'/content'), ('POST',file_id+'/complete')]:
        status,data,challenge=request(BASE+'files/'+suffix,{},method=verb)
        require(status==401 and not challenge and isinstance(data,dict),'Expected Customer JSON guard for '+suffix)
        print('PASS Customer upload guard', verb, suffix.split('/')[-1])
    checks=[('session',None,401)]
    checks += [('mobile/customer/assignments/1/location/live/'+op,{},401) for op in ('watch','snapshot','unwatch')]
    checks += [('mobile/'+role+'/assignments/1/location/live/'+op,{},401)
               for role in ROLES for op in ('start','renew','update','end')]
    checks += [('mobile/customer/assignments/1/location/'+op,{},401) for op in ('request','read')]
    checks += [('mobile/'+role+'/matching/'+suffix,body,401) for role in ROLES
               for suffix,body in [('capability',None),('consent/start',{}),('consent/end',{}),('check-in',{})]]
    checks += [('mobile/'+role+'/current-stop'+suffix,body,401) for role in ROLES
               for suffix,body in [('',None),('/start',{}),('/end',{})]]
    checks += [('mobile/'+role+'/assignments/1/location/reply',{},401) for role in ROLES]
    checks += [(path,None,401) for path in ('profile','shipments','shipments/1/payments','bookings?per_page=50','invoices',
              'payments/invoices/1/requests/'+file_id,
              'notifications','mobile/customer/dashboard','mobile/customer/assignments/1/confirmation?revision=7',
              'mobile/driver/deliveries/1')]
    checks += [('mobile/'+role+'/realtime/token',{},401) for role in ['customer','agent','driver']]
    checks += [('mobile/'+role+'/'+path,None,401) for role in ROLES
               for path in ('dashboard','assignments','activity?after=0','wallet')]
    checks += [('auth/'+action,{},422 if action in ('register','login','password/forgot','password/reset') else 401) for action in CUSTOMER]
    for role in ROLES:
        for action,code in [('login',422),('me',401),('logout',204),('password/forgot',422),('password/reset',422)]:
            checks.append(('mobile/'+role+'/auth/'+action,None if action=='me' else {},code))
        for action in ['session','application','documents','email/send','phone/send']:
            body=None if action=='application' else {}
            checks.append(('mobile/'+role+'/onboarding/'+action,body,422 if action=='session' else 401))
    for route,body,expected in checks:
        status,data,challenge=request(BASE+route,body)
        require(status==expected and not challenge and (status==204 or isinstance(data,dict)),
                route+' expected Laravel '+str(expected)+', received '+str(status))
        print('PASS',route,status)

def install(path,source,updated):
    if source==updated:
        probe()
        return
    backup='/var/backups/nwc-staging-'+datetime.datetime.now().strftime('%Y%m%d-%H%M%S-%f')+'.conf'
    root('install','-m','600',str(path),backup)
    print('Backup',backup)
    require(root('cat',str(path)).stdout==source,'Map changed during deployment.')
    def replace(content):
        temp=root('mktemp',str(path)+'.tmp.XXXXXXXX').stdout.strip()
        try:
            root('cp','-p',str(path),temp)
            root('tee',temp,body=content)
            root('mv','-f',temp,str(path))
        finally:
            root('rm','-f',temp)
    def reload():
        root('nginx','-t')
        root('systemctl','reload','nginx')
        time.sleep(2)
    try:
        replace(updated)
        reload()
        probe()
    except BaseException:
        replace(source)
        reload()
        print('Previous Nginx configuration restored.')
        raise

def customer(account):
    email,password=account['email'],account['password']
    status,result,_=request(BASE+'auth/login',{'identifier':email,'password':password})
    require(status==200 and isinstance(result,dict),'Customer login HTTP '+str(status))
    session=result.get('meta',{}).get('mobileSession',{})
    token,csrf=session.get('token'),session.get('csrfToken')
    require(token and csrf,'Customer mobile token or CSRF token missing.')
    try:
        # Only age the portal session created by this invocation. Never expose tokens in argv.
        force_expiry = r"""
require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!$app->environment('staging') || rtrim(config('app.url'),'/')!=='https://staging.newworldcargo.com') exit(2);
$raw=stream_get_contents(STDIN);
$grant=Modules\CustomerPortalApi\Services\Portal\StagingDeviceGrant::lookup('customer',$raw);
if (!$grant || !$grant->portal_session_id) exit(3);
$n=Illuminate\Support\Facades\DB::table('customer_portal_bff_sessions')
    ->where('id',$grant->portal_session_id)->where('user_id',$grant->user_id)
    ->where('token_hash',hash('sha256',$raw))->whereNull('revoked_at')
    ->update(['expires_at'=>now()->subMinute()]);
exit($n===1?0:4);
"""
        for attempt in range(2):
            if attempt and not account.get('profile'):
                require(run('php','-r',force_expiry,body=token,must=False).returncode==0,
                        'Customer test grant missing or unable to age this test session.')
            status,info,_=request(BASE+'session',token=token)
            require(status==200 and info.get('data',{}).get('id') is not None and
                    str(info['data']['id'])==str(result['data']['id'])==account['uid'],'Customer session identity mismatch.')
    finally:
        require(request(BASE+'auth/logout',{},token,csrf)[0]==204,'Customer logout failed.')
        status,info,_=request(BASE+'session',token=token)
        require(status==401 and isinstance(info,dict),'Customer token remained active.')
    if account.get('profile'):
        print('PASS Customer-only login, persistence, logout and revocation')
    else:
        print('PASS customer login, renewal after forced expiry, logout and revocation')

def secret(prompt):
    import getpass, warnings
    require(sys.stdin.isatty(), 'Use a private terminal for live session and reset checks.')
    with warnings.catch_warnings():
        warnings.simplefilter('error',getpass.GetPassWarning)
        return getpass.getpass(prompt)

def sessions(account, roles):
    mobile=[role for role in roles if role in ROLES]
    if mobile:
        raw=json.dumps({role: {'email':account['email'],'password':account['password']} for role in mobile})
        p=run('php','scripts/mobile-auth-smoke.php','--stdin',*mobile,body=raw,must=False)
        for line in p.stdout.splitlines():
            if line.startswith(('PASS ','FAIL ','PENDING ')): print(line)
        require(p.returncode==0,'Mobile session checks incomplete.')
    if 'customer' in roles:
        customer(account)
    print('PASS requested session tests')

def otp_reset(role, account):
    uid=account['uid']
    customer_role=role=='customer'
    auth=BASE+('auth/' if customer_role else 'mobile/'+role+'/auth/')
    me=BASE+'session' if customer_role else auth+'me'
    def login(password):
        status,info,_=request(auth+'login',{'identifier':account['email'],'password':password})
        require(status==200 and isinstance(info,dict),role+' login HTTP '+str(status))
        session=info['meta']['mobileSession'] if customer_role else info['data']
        token=session['token'] if customer_role else session['access_token']
        return token,session.get('csrfToken')
    def check(token):
        status,info,_=request(me,token=token)
        require(status==200 and str(info['data']['id' if customer_role else 'user_id'])==uid,
                'Session identity mismatch.')
    def logout(token,csrf):
        require(request(auth+'logout',{},token,csrf)[0]==204,'Logout failed.')
        status,body,_=request(me,token=token)
        require(status==401 and isinstance(body,dict),'Token remained usable after logout.')
    scope='Customer-only' if account.get('profile') else 'shared staging'
    print('This sends a code to the account email and changes the '+scope+' password.')
    require(input('Type RESET '+role+' to proceed: ')=='RESET '+role,'Cancelled.')
    old=account['password']
    new=secret('New unique staging test password (12-64 ASCII characters): ')
    require(12<=len(new)<=64 and new.isascii() and new.isprintable() and new.strip()==new and
            new!=old and new==secret('Repeat new password: '),'Invalid or mismatched password.')
    token,csrf=login(old)
    try:
        check(token)
        check(token)
        print('PASS '+role+' login and persistence before reset')
        identifier={'identifier':account['email']}
        status,resp,_=request(auth+'password/forgot',identifier)
        require(status==200 and isinstance(resp,dict),'OTP request HTTP '+str(status))
        otp=secret('Enter the six-digit code from the account email within 10 minutes: ')
        require(re.fullmatch('[0-9]{6}',otp),'Expected six digits.')
        body=dict(identifier,code=otp,password=new,password_confirmation=new)
        status,response,_=request(auth+'password/reset',body)
        require(status==200 and isinstance(response,dict),'Reset HTTP '+str(status))
        print('PASS '+role+' OTP accepted and '+scope+' password changed')
        status,info,_=request(me,token=token)
        require(status==401 and isinstance(info,dict),'Pre-reset token remained usable.')
        token=None
        status,info,_=request(auth+'password/reset',body)
        require(status==422 and isinstance(info,dict),'OTP replay was not rejected as expected.')
        status,info,_=request(auth+'login',dict(identifier,password=old))
        require(status==401 and isinstance(info,dict),'Old password rejection unconfirmed HTTP '+str(status))
        print('PASS OTP single use, previous token revoked and old password rejected')
    finally:
        if token: logout(token,csrf)
    token,csrf=login(new)
    try:
        check(token)
        check(token)
    finally:
        logout(token,csrf)
    print('PASS '+role+' new password, session persistence, logout and revocation')


def main():
    parser=argparse.ArgumentParser()
    parser.add_argument('--apply',action='store_true')
    parser.add_argument('--tester-ip')
    parser.add_argument('--sessions',action='store_true')
    parser.add_argument('--otp-reset',choices=['customer','agent','driver'])
    parser.add_argument('--user-id',type=int,help='Enrolled users.id when multiple accounts exist')
    parser.add_argument('--role',choices=['customer',*ROLES],help='Check one app instead of all three')
    args=parser.parse_args()
    require(args.user_id is None or args.user_id>0,'Expected a positive user ID.')
    require(not args.otp_reset or not (args.apply or args.sessions or args.role),'Run --otp-reset separately.')
    require(not args.tester_ip or args.apply,'--tester-ip requires --apply.')
    preflight()
    selected=args.otp_reset or args.role
    roles=[selected] if selected else ['customer',*ROLES]
    account=enrolled_user(args.user_id,roles)
    if args.otp_reset or args.sessions:
        require(account.get('initialized',True), 'First set a Customer password through Forgot password in the app.')
        prompt='Current Customer app password (hidden): ' if account.get('profile') else 'Current staging password (hidden): '
        account['password']=secret(prompt)
        require(account['password'],'A password is required.')
    if args.otp_reset:
        otp_reset(args.otp_reset,account)
        return
    if args.apply:
        if os.geteuid()!=0:
            subprocess.run(['sudo','-v'],check=True)
        path,source=locate()
        updated,_=render(original(source),args.tester_ip)
        require(input('Direct staging Nginx and isolated DB/cache confirmed? Type STAGING: ')=='STAGING','Cancelled.')
        run('php','artisan','route:clear')
        routes=run('php','artisan','route:list','--path=api/v1','--no-ansi').stdout
        require(all('api/v1/mobile/{role}/auth/'+action in routes for action in
                    ['login','me','logout','password/forgot','password/reset']),
                'Missing mobile routes. Check the deployed branch, route cache and INSTALLATION setting.')
        install(path,source,updated)
    else:
        probe()
    if args.sessions:
        sessions(account,roles)
    else:
        print('PENDING authenticated login and logout checks require --sessions in a private terminal.')

if __name__=='__main__':
    try: main()
    except Stop as e:
        print('STOP',str(e))
        sys.exit(1)
    except Exception as e:
        print('STOP',type(e).__name__,'Check staging logs locally. Do not share secrets.')
        sys.exit(2)
