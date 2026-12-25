<?php
if (PHP_SAPI !== 'cli' || is_file(__DIR__.'/../.env') || is_file(__DIR__.'/../bootstrap/cache/config.php')) {
    exit("Use a disposable clean copy only.\n");
}
chdir(dirname(__DIR__));
foreach (['APP_ENV'=>'testing','DB_CONNECTION'=>'sqlite','DB_DATABASE'=>':memory:', 'SESSION_DRIVER'=>'database','CACHE_STORE'=>'array','APP_KEY'=>'base64:'.base64_encode(random_bytes(32))] as $key=>$value) {
    putenv("$key=$value");
    $_SERVER[$key] = $_ENV[$key] = $value;
}
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:' || config('database.connections.sqlite.url')) {
    throw new RuntimeException('Expected isolated SQLite.');
}
Illuminate\Support\Facades\Artisan::call('migrate', ['--force'=>true]);
config(['installer.installed_path'=>__FILE__]);
foreach (['/login'=>200,'/register'=>200,'/dashboard'=>302,'/install/database'=>404,'/__upi_deployment_check'=>404,'/api/v1/accounts'=>401] as $path=>$expected) {
    $req = Illuminate\Http\Request::create('https://localhost'.$path);
    $res = $kernel->handle($req);
    echo $path.' '.$res->getStatusCode().PHP_EOL;
    if ($res->getStatusCode() !== $expected || ($expected===200 && !$res->headers->hasCacheControlDirective('no-store'))) {
        throw new RuntimeException("Unexpected response for $path");
    }
    $kernel->terminate($req,$res);
}
