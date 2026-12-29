#!/usr/bin/env python3
"""From the staging Laravel root run python3 scripts/staging-auth.py --apply.
No git, migrations, account creation, password changes or production calls.
Only for a directly exposed staging Nginx with a dedicated Basic auth map.
"""
import argparse, datetime, http.client, ipaddress, json, os, re, ssl, subprocess, sys, time
from pathlib import Path

HOST = 'staging.newworldcargo.com'
BASE = '/api/v1/'
APP = Path(__file__).resolve().parents[1]
ROOT = Path('/srv/nwc-staging')
CREDS = ROOT / 'shared/mobile-test-credentials.json'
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
    p = subprocess.run(cmd, input=body, capture_output=True, text=True, timeout=100)
    if must:
        require(p.returncode == 0, 'Command failed: '+cmd[0]+' '+cmd[1])
    return p

def root(*cmd, **kwargs):
    return run(*([] if os.geteuid()==0 else ['sudo','-n']), *cmd, **kwargs)

def render(source, address):
    ip = ipaddress.ip_address(address)
    require(ip.is_global and not ip.is_multicast, 'Use a single public tester IP.')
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
    rules = (BEGIN+'\n'+geo+'map "$host:$request_method:$request_uri" $nwc_staging_extra {\n'
             '    default "NWC Staging";\n'
             r'    ~^staging\.newworldcargo\.com:POST:/api/v1/mobile/(agent|driver)/auth/password/(forgot|reset)(?:\?.*)?$ off;'+'\n'
             r'    ~^staging\.newworldcargo\.com:GET:/api/v1/session(?:\?.*)?$ $nwc_staging_customer_gate;'+'\n'
             r'    ~^staging\.newworldcargo\.com:POST:/api/v1/auth/('+'|'.join(CUSTOMER)+r')(?:\?.*)?$ $nwc_staging_customer_gate;'+'\n'
             '}\n'+END+'\n')
    block = m[0]
    block = re.sub(r'default\s+["\']NWC Staging["\']\s*;', 'default $nwc_staging_extra;', block)
    return clean[:m.start()]+rules+block+clean[m.end():], var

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
    if os.geteuid()!=0:
        subprocess.run(['sudo','-v'],check=True)
    check = r"""
require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!$app->environment('staging') || rtrim(config('app.url'),'/')!=='https://staging.newworldcargo.com'
    || config('app.debug') || !in_array(config('mail.default'),['log','array'],true)
    || in_array(config('cache.default'),['array','null'],true)) exit(1);
foreach (['users','drivers','customer_portal_bff_sessions'] as $name)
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
    otp_test = r"""
require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!$app->environment('staging')) exit(1);
config(['cache.default'=>'array','mail.default'=>'array']);
Illuminate\Support\Facades\Mail::fake();
$u = new App\Models\User();
$u->forceFill(['id'=>-1,'email'=>'otp-smoke@example.test','name'=>'Staging OTP','verified'=>true]);
$challenge = app(Modules\CustomerPortalApi\Services\Portal\PortalPasswordChallenge::class);
$challenge->send($u);
$challenge->send($u);
$messages = Illuminate\Support\Facades\Mail::sent(App\Mail\OTPMail::class);
if ($messages->count() !== 1) exit(2);
$code = (string) $messages->first()->otp;
if (!preg_match('/^[0-9]{6}$/D',$code) || $challenge->consume($u,'000000') ||
    !$challenge->consume($u,$code) || $challenge->consume($u,$code)) exit(3);
echo 'OTP_OK';
"""
    test=run('php','-r',otp_test,must=False)
    require(test.returncode==0 and test.stdout.endswith('OTP_OK'),'OTP service test failed using in-memory cache and fake mail.')
    print('PASS in-memory OTP generation, resend limit, wrong code and single use')

def migration_report():
    p=run('php','scripts/mobile-auth-smoke.php','--migrations-only',must=False)
    for line in p.stdout.splitlines():
        if line.startswith(('PENDING ','PASS Registered','FAIL Registered','FAIL Migration')): print(line)
    require(p.returncode==0, 'Review migration status first. No migrations were applied.')

def request(path, body=None, token=None, csrf=None):
    # Connect only to the local TLS virtual host. Never follow redirects.
    import socket
    conn = http.client.HTTPSConnection(HOST,timeout=15,context=ssl.create_default_context())
    conn._create_connection = lambda addr,*args,**kw: socket.create_connection(('127.0.0.1',443),timeout=15)
    headers={'X-NWC-Mobile-Client':'1','Accept':'application/json','Content-Type':'application/json'}
    if token: headers['Authorization']='Bearer '+token
    if csrf: headers['X-CSRF-Token']=csrf
    try:
        conn.request('GET' if body is None else 'POST',path,None if body is None else json.dumps(body),headers)
        r=conn.getresponse()
        raw=r.read(65536)
        is_json='application/json' in r.getheader('Content-Type','')
        return r.status, json.loads(raw) if is_json and raw else None, r.getheader('WWW-Authenticate','')
    finally:
        conn.close()

def probe():
    for path in ('/','/admin',BASE+'readyz',BASE+'auth/login'):
        status,_,challenge=request(path)
        require(status==401 and 'NWC Staging' in challenge, 'Expected Basic protection on GET '+path)
    print('PASS Basic protection on homepage, admin, readiness and wrong method')
    checks=[('session',None,401)]
    checks += [('auth/'+action,{},422 if action in ('register','login','password/forgot','password/reset') else 401) for action in CUSTOMER]
    for role in ROLES:
        for action,code in [('login',422),('me',401),('logout',204),('password/forgot',422),('password/reset',422)]:
            checks.append(('mobile/'+role+'/auth/'+action,None if action=='me' else {},code))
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

def customer(data):
    account=data.get('customer') or data.get('accounts',{}).get('customer') or {}
    email=account.get('email') or data.get('customer_email')
    password=account.get('password') or data.get('customer_password')
    require(email and password,'Missing synthetic customer email/password in protected fixture.')
    status,result,_=request(BASE+'auth/login',{'identifier':email,'password':password})
    require(status==200 and isinstance(result,dict),'Customer login HTTP '+str(status))
    session=result.get('meta',{}).get('mobileSession',{})
    token,csrf=session.get('token'),session.get('csrfToken')
    require(token and csrf,'Customer mobile token or CSRF token missing.')
    try:
        for _ in range(2):
            status,info,_=request(BASE+'session',token=token)
            require(status==200 and info.get('data',{}).get('id') is not None and
                    info['data']['id']==result['data']['id'],'Customer session identity mismatch.')
    finally:
        require(request(BASE+'auth/logout',{},token,csrf)[0]==204,'Customer logout failed.')
        status,info,_=request(BASE+'session',token=token)
        require(status==401 and isinstance(info,dict),'Customer token remained active.')
    print('PASS customer login, session persistence, logout and revocation')

def sessions():
    require(root('stat','-c','%u:%a',str(CREDS)).stdout.strip() in ('0:400','0:600'),
            'Expected a root-owned synthetic fixture with mode 400 or 600.')
    raw=root('cat',str(CREDS)).stdout
    p=run('php','scripts/mobile-auth-smoke.php','--stdin',body=raw,must=False)
    for line in p.stdout.splitlines():
        if line.startswith(('PASS ','FAIL ','PENDING ')): print(line)
    data=json.loads(raw)
    customer(data)
    require(p.returncode==0,'Agent or driver checks incomplete.')
    print('PASS all three session tests. Actual OTP delivery and reset still need a controlled fixture.')

def main():
    parser=argparse.ArgumentParser()
    parser.add_argument('--apply',action='store_true')
    parser.add_argument('--tester-ip')
    parser.add_argument('--sessions',action='store_true')
    args=parser.parse_args()
    preflight()
    if args.apply:
        address=args.tester_ip or input('Public IP of test phone or its Wi-Fi network: ').strip()
        path,source=locate()
        updated,_=render(original(source),address)
        require(input('Direct staging Nginx, isolated DB/cache, no proxy sharing loopback? Type STAGING: ')=='STAGING','Cancelled.')
        run('php','artisan','route:clear')
        routes=run('php','artisan','route:list','--path=api/v1','--no-ansi').stdout
        require(all('api/v1/mobile/{role}/auth/'+action in routes for action in
                    ['login','me','logout','password/forgot','password/reset']),
                'Missing mobile routes. Check the deployed branch, route cache and INSTALLATION setting.')
        install(path,source,updated)
    else:
        probe()
    if args.sessions or args.apply: sessions()

if __name__=='__main__':
    try: main()
    except Stop as e:
        print('STOP',str(e))
        sys.exit(1)
    except Exception as e:
        print('STOP',type(e).__name__,'Check staging logs locally. Do not share secrets.')
        sys.exit(2)
