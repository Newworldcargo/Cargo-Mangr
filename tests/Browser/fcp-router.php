<?php
// Local-only UAT, using a disposable database. Never configure on a public server.
$db=getenv('FCP_TEST_DB');
if(getenv('APP_ENV')!=='testing' || !preg_match('~^/tmp/nwc-fcp-uat-[a-f0-9]+/database.sqlite$~',$db?:'') || !is_file($db)){http_response_code(403);exit;}
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if(str_starts_with($path,'/assets/')){
    $file=realpath(__DIR__.'/../../public'.$path);$root=realpath(__DIR__.'/../../public/assets').DIRECTORY_SEPARATOR;
    if($file && str_starts_with($file,$root) && is_file($file)) { $types=['js'=>'application/javascript','css'=>'text/css','png'=>'image/png','jpg'=>'image/jpeg','svg'=>'image/svg+xml','woff2'=>'font/woff2'];header('Content-Type: '.($types[pathinfo($file,PATHINFO_EXTENSION)]??'application/octet-stream'));readfile($file); } else http_response_code(404);exit;
}
if(!str_starts_with($path,'/fcp') && $path!=='/api/fcp/rate' && $path!=='/livewire/livewire.js'){http_response_code(404);exit;}
$_SERVER['DB_CONNECTION'] = $_ENV['DB_CONNECTION'] = 'sqlite';
$_SERVER['DB_DATABASE'] = $_ENV['DB_DATABASE'] = $db;
$_SERVER['CACHE_DRIVER'] = $_ENV['CACHE_DRIVER'] = 'array';
$_SERVER['APP_CONFIG_CACHE'] = $_ENV['APP_CONFIG_CACHE'] = dirname($db).'/config.testing.php';
require __DIR__.'/../../vendor/autoload.php';
$app=require __DIR__.'/../../bootstrap/app.php';$request=Illuminate\Http\Request::capture();$app->instance('request',$request);$kernel=$app->make(Illuminate\Contracts\Http\Kernel::class);$kernel->bootstrap();
config(['session.driver'=>'file','session.files'=>dirname($db).'/sessions','session.secure'=>false,'session.domain'=>null,'session.cookie'=>'fcp_uat','mail.default'=>'array','app.url'=>'http://'.$_SERVER['HTTP_HOST']]);
Illuminate\Support\Facades\Queue::fake();Illuminate\Support\Facades\Mail::fake();
$app->register(Modules\Fcp\Providers\FcpServiceProvider::class);$app['router']->getRoutes()->refreshNameLookups();$app['router']->getRoutes()->refreshActionLookups();
Illuminate\Support\Facades\Auth::guard()->setUser(App\Models\User::where('email','fcp@test.example')->firstOrFail());
$response=$kernel->handle($request);$response->send();$kernel->terminate($request,$response);
