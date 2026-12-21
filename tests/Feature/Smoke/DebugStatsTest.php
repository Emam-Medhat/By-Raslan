<?php

namespace Tests\Feature\Smoke;

use App\Models\User;
use App\Modules\Identity\Database\Seeders\IdentitySeeder;
use App\Modules\Organization\Database\Seeders\OrganizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DebugStatsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(IdentitySeeder::class);
        $this->seed(OrganizationSeeder::class);
    }

    public function test_debug_stats(): void
    {
        $owner = User::where('is_owner', true)->firstOrFail();
        
        try {
            $response = $this->actingAs($owner)->get('/statistics');
            echo "Status: " . $response->getStatusCode() . "\n";
            $content = $response->getContent();
            if (strpos($content, 'حدث خطأ') !== false) {
                echo "Error message found in response\n";
            }
            if (strpos($content, 'Undefined') !== false || strpos($content, 'ErrorException') !== false) {
                echo "Raw error found in response\n";
            }
            $this->assertTrue(true, 'Status: ' . $response->getStatusCode() . ', Content length: ' . strlen($content));
        } catch (Throwable $e) {
            $this->assertTrue(false, 'Exception: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
        }
    }
}
