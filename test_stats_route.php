<?php

use App\Models\User;
use App\Modules\Identity\Database\Seeders\IdentitySeeder;
use App\Modules\Organization\Database\Seeders\OrganizationSeeder;

require __DIR__ . '/vendor/autoload.php';

$app = require __DIR__ . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

// Seed database
$kernel->call('migrate:fresh', ['--seed' => false]);
$kernel->call('db:seed', ['--class' => IdentitySeeder::class]);
$kernel->call('db:seed', ['--class' => OrganizationSeeder::class]);

$owner = User::where('is_owner', true)->first();
echo "Owner: " . ($owner ? $owner->name : 'NOT FOUND') . "\n";

try {
    $response = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle(
        Symfony\Component\HttpFoundation\Request::create('/statistics', 'GET')
    );
    echo "Status: " . $response->getStatusCode() . "\n";
} catch (Throwable $e) {
    echo "Error: " . $e->getMessage() . "\n";
    echo "File: " . $e->getFile() . ":" . $e->getLine() . "\n";
}
