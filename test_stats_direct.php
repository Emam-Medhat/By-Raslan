<?php

use App\Models\User;
use App\Modules\Identity\Database\Seeders\IdentitySeeder;
use App\Modules\Organization\Database\Seeders\OrganizationSeeder;

require __DIR__ . '/vendor/autoload.php';

$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$owner = User::where('is_owner', true)->first();
if (!$owner) {
    $app->make(Illuminate\Contracts\Console\Kernel::class)->call('db:seed', ['--class' => IdentitySeeder::class]);
    $app->make(Illuminate\Contracts\Console\Kernel::class)->call('db:seed', ['--class' => OrganizationSeeder::class]);
    $owner = User::where('is_owner', true)->first();
}

try {
    $app->instance('auth', $app->make('auth')->guard()->shouldReceive('user')->andReturn($owner));
    $response = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle(
        Symfony\Component\HttpFoundation\Request::create('/statistics', 'GET')
    );
    echo "Status: " . $response->getStatusCode() . PHP_EOL;
    $content = $response->getContent();
    if (stripos($content, 'error') !== false) {
        echo "Contains error marker\n";
    }
} catch (Throwable $e) {
    echo "Error: " . $e->getMessage() . PHP_EOL;
    echo "File: " . $e->getFile() . ":" . $e->getLine() . PHP_EOL;
}
