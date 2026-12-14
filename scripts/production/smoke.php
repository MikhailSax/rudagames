<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\MaintenanceModeBypassCookie;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

if (count($argv) !== 3 || ! in_array($argv[2], ['runtime', 'normal', 'maintenance'], true) || ! chdir($argv[1])) {
    fwrite(STDERR, "Usage: smoke.php APP_DIRECTORY runtime|normal|maintenance\n");
    exit(2);
}

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

if ($argv[2] === 'runtime') {
    $databasePath = implode(DIRECTORY_SEPARATOR, [getcwd(), 'database', 'database.sqlite']);
    $frameworkPath = implode(DIRECTORY_SEPARATOR, [getcwd(), 'storage', 'framework']);
    $valid = config('database.default') === 'sqlite'
        && is_file('database/database.sqlite')
        && realpath(config('database.connections.sqlite.database')) === $databasePath
        && config('app.maintenance.driver') === 'file'
        && realpath($app->storagePath('framework')) === $frameworkPath;
    if (! $valid) {
        fwrite(STDERR, "Expected application-local SQLite and file-based maintenance\n");
        exit(1);
    }

    echo "RUNTIME_OK\n";
    exit(0);
}

$maintenance = $argv[2] === 'maintenance';
if ($app->isDownForMaintenance() !== $maintenance) {
    fwrite(STDERR, "Unexpected maintenance state\n");
    exit(1);
}

config(['session.driver' => 'array', 'cache.default' => 'array']);
$origin = rtrim(config('app.url'), '/');
$url = $origin.'/admin/outreach';
$app->instance('request', Request::create($url));
Auth::guard('web')->setUser(User::query()->firstOrFail());

$cookie = [];
if ($maintenance) {
    $secret = $app->maintenanceMode()->data()['secret'] ?? null;
    if (! is_string($secret) || $secret === '') {
        fwrite(STDERR, "Maintenance bypass secret is missing\n");
        exit(1);
    }
    $blocked = $kernel->handle(Request::create($url));
    printf("maintenance /admin/outreach without cookie %d\n", $blocked->getStatusCode());
    if ($blocked->getStatusCode() !== 503) {
        fwrite(STDERR, "Admin route must return 503 without the maintenance cookie\n");
        exit(1);
    }
    $cookie['laravel_maintenance'] = MaintenanceModeBypassCookie::create($secret)->getValue();
}

$routes = ['/admin/analytics', '/admin/games', '/admin/teams', '/admin/players', '/admin/import', '/admin/feedback', '/admin/clients/chat', '/admin/outreach'];
foreach ($routes as $uri) {
    $response = $kernel->handle(Request::create($origin.$uri, 'GET', [], $cookie));
    printf("%s staff %s %d\n", $argv[2], $uri, $response->getStatusCode());
    if ($response->getStatusCode() !== 200 || strlen($response->getContent()) < 512) {
        exit(1);
    }
}
