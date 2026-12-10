<?php

namespace Tests\Feature\Trips;

use App\Models\User;
use App\Modules\Identity\Database\Seeders\IdentitySeeder;
use App\Modules\Identity\Models\Permission;
use App\Modules\Organization\Database\Seeders\OrganizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TripModuleTest extends TestCase
{
    use RefreshDatabase;
    protected function setUp(): void { parent::setUp(); $this->seed(IdentitySeeder::class); $this->seed(OrganizationSeeder::class); }
    private function makeUser(array $perms = []): User {
        $owner = User::where('is_owner', true)->firstOrFail();
        $u = User::create(['name'=>'U'.uniqid(),'phone'=>'01'.random_int(100000000,999999999),'password'=>'password123','active'=>true]);
        foreach ($perms as $p) { Permission::firstOrCreate(['id'=>$p],['grp'=>'t','label'=>$p]); $u->permissions()->attach($p,['granted_by'=>$owner->id]); }
        return $u->fresh();
    }

    public function test_trips_permissions(): void
    {
        $this->get('/trips')->assertRedirect('/login');
        $user = $this->makeUser(['nav.dashboard']); // has nav perms but not nav.trips
        $this->actingAs($user)->get('/trips')->assertForbidden();
        $viewer = $this->makeUser(['trips.load','nav.trips']);
        $this->actingAs($viewer)->get('/trips')->assertOk();
        $this->actingAs($viewer)->get('/trips/create')->assertOk();
    }
}
