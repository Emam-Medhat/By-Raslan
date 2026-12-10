<?php

namespace Tests\Feature\Production;

use App\Models\User;
use App\Modules\Catalog\Models\Item;
use App\Modules\Identity\Database\Seeders\IdentitySeeder;
use App\Modules\Identity\Models\Permission;
use App\Modules\Organization\Database\Seeders\OrganizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductionModuleTest extends TestCase
{
    use RefreshDatabase;
    protected function setUp(): void { parent::setUp(); $this->seed(IdentitySeeder::class); $this->seed(OrganizationSeeder::class); }
    private function owner(): User { return User::where('is_owner', true)->firstOrFail(); }
    private function makeUser(array $perms = []): User {
        $u = User::create(['name'=>'U'.uniqid(),'phone'=>'01'.random_int(100000000,999999999),'password'=>'password123','active'=>true]);
        foreach ($perms as $p) { Permission::firstOrCreate(['id'=>$p],['grp'=>'t','label'=>$p]); $u->permissions()->attach($p,['granted_by'=>$this->owner()->id]); }
        return $u->fresh();
    }

    public function test_production_pages_permissions(): void
    {
        $this->get('/production')->assertRedirect('/login');
        $user = $this->makeUser([]);
        $this->actingAs($user)->get('/production')->assertForbidden();
        $viewer = $this->makeUser(['stock.view','nav.production']);
        $this->actingAs($viewer)->get('/production')->assertOk();
        $this->actingAs($this->makeUser(['prod.orders','nav.production_station']))->get('/production/station')->assertOk();
    }
}
