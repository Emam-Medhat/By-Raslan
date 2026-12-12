<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Catalog\Models\Item;
use App\Modules\Catalog\Models\Price;
use App\Modules\Identity\Database\Seeders\IdentitySeeder;
use App\Modules\Organization\Database\Seeders\OrganizationSeeder;
use App\Modules\Organization\Models\Location;
use App\Modules\Returns\Models\SalesReturn;
use App\Modules\Sales\Models\Sale;
use App\Modules\Sales\Models\Shift;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class P0SmokeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(IdentitySeeder::class);
        $this->seed(OrganizationSeeder::class);
    }

    private function owner(): User
    {
        return User::where('is_owner', true)->firstOrFail();
    }

    public function test_reservation_pages_render(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner)->get('/reservations')->assertOk();
        $this->actingAs($owner)->get('/reservations/create')->assertOk();
        $this->actingAs($owner)->get('/reports/factory-reservations')->assertOk();
    }

    public function test_returns_index_and_create_render(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner)->get('/returns')->assertOk();
        $this->actingAs($owner)->get('/returns/create')->assertOk();
    }

    public function test_branch_page_renders(): void
    {
        $owner = $this->owner();
        $location = Location::find('factory') ?? Location::firstOrFail();
        $this->actingAs($owner)->get(route('branches.show', $location))->assertOk();
    }
}
