<?php

namespace Tests\Feature\Organization;

use App\Models\User;
use App\Modules\Identity\Database\Seeders\IdentitySeeder;
use App\Modules\Identity\Models\Permission;
use App\Modules\Organization\Models\Location;
use App\Modules\Organization\Models\LocationUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrganizationModuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(IdentitySeeder::class);
    }

    private function owner(): User
    {
        return User::where('is_owner', true)->firstOrFail();
    }

    private function makeUser(array $perms = []): User
    {
        $user = User::create([
            'name' => 'U '.uniqid(),
            'phone' => '01'.random_int(100000000, 999999999),
            'password' => 'password123',
            'active' => true,
        ]);
        foreach ($perms as $p) {
            Permission::firstOrCreate(['id' => $p], ['grp' => 'test', 'label' => $p]);
            $user->permissions()->attach($p, ['granted_by' => $this->owner()->id]);
        }
        return $user->fresh();
    }

    public function test_locations_index_and_branch_page_render_for_stock_viewer(): void
    {
        $viewer = $this->makeUser(['stock.view', 'nav.locations']);
        $loc = Location::create(['id' => 'shop-1', 'name' => 'فرع 1', 'type' => 'shop', 'active' => true, 'sort' => 1]);

        $this->actingAs($viewer)->get('/locations')->assertOk()->assertSee('المواقع')->assertSee('فرع 1');
        $this->actingAs($viewer)->get(route('branches.show', $loc))->assertOk()->assertSee('فرع 1');
    }

    public function test_location_create_edit_update_toggle_and_validation(): void
    {
        $admin = $this->makeUser(['stock.view', 'settings.edit', 'nav.locations']);

        $this->actingAs($admin)->get('/locations')->assertOk();
        $this->actingAs($admin)->post('/locations', [
            '_form' => 'location_create',
            'id' => 'dark-1',
            'name' => 'دارك 1',
            'type' => 'dark',
            'city' => 'Cairo',
        ])->assertRedirect(route('locations.index'));
        $this->assertDatabaseHas('locations', ['id' => 'dark-1', 'name' => 'دارك 1', 'type' => 'dark', 'active' => true]);

        // invalid id format
        $this->actingAs($admin)->post('/locations', [
            '_form' => 'location_create',
            'id' => 'Bad ID',
            'name' => 'X',
            'type' => 'shop',
        ])->assertSessionHasErrors('id');

        // edit/update
        $loc = Location::find('dark-1');
        $this->actingAs($admin)->get(route('locations.edit', $loc))->assertOk()->assertSee('تعديل الموقع');
        $this->actingAs($admin)->put(route('locations.update', $loc), [
            'name' => 'دارك معدل',
            'type' => 'dark',
            'parent_id' => '',
            'city' => 'Giza',
        ])->assertRedirect(route('locations.index'));
        $this->assertDatabaseHas('locations', ['id' => 'dark-1', 'name' => 'دارك معدل', 'city' => 'Giza']);

        // cannot self-parent
        $this->actingAs($admin)->put(route('locations.update', $loc), [
            'name' => 'دارك معدل',
            'type' => 'dark',
            'parent_id' => 'dark-1',
            'city' => 'Giza',
        ])->assertSessionHasErrors('parent_id');

        // toggle
        $this->actingAs($admin)->post(route('locations.toggle', $loc))->assertRedirect();
        $this->assertFalse((bool) $loc->fresh()->active);
        $this->actingAs($admin)->post(route('locations.toggle', $loc))->assertRedirect();
        $this->assertTrue((bool) $loc->fresh()->active);
    }

    public function test_location_permissions_enforced(): void
    {
        $user = $this->makeUser([]); // no stock.view
        $loc = Location::create(['id' => 's1', 'name' => 'S1', 'type' => 'shop', 'active' => true, 'sort' => 1]);

        $this->actingAs($user)->get('/locations')->assertForbidden();
        $this->actingAs($user)->get(route('branches.show', $loc))->assertForbidden();
        $this->actingAs($user)->post('/locations', ['id' => 'x1', 'name' => 'X', 'type' => 'shop'])->assertForbidden();
    }

    public function test_location_user_assignment_update_remove_and_location_binding(): void
    {
        $owner = $this->owner();
        $locA = Location::create(['id' => 'a', 'name' => 'A', 'type' => 'shop', 'active' => true, 'sort' => 1]);
        $locB = Location::create(['id' => 'b', 'name' => 'B', 'type' => 'shop', 'active' => true, 'sort' => 2]);
        $user = $this->makeUser();

        $this->actingAs($owner)->get(route('locations.users.index', $locA))->assertOk()->assertSee('مستخدمو الفرع');
        $this->actingAs($owner)->post(route('locations.users.store', $locA), [
            'user_id' => $user->id,
            'role' => 'cashier',
            'is_primary' => 0,
        ])->assertRedirect();
        $assignment = LocationUser::where('location_id', 'a')->where('user_id', $user->id)->firstOrFail();

        // update
        $this->actingAs($owner)->put(route('locations.users.update', [$locA, $assignment]), [
            'role' => 'manager',
            'is_primary' => 1,
        ])->assertRedirect(route('locations.users.index', $locA));
        $this->assertDatabaseHas('location_user', ['id' => $assignment->id, 'role' => 'manager', 'is_primary' => true]);

        // cannot modify assignment through wrong location
        $this->actingAs($owner)->put(route('locations.users.update', [$locB, $assignment]), [
            'role' => 'staff',
            'is_primary' => 0,
        ])->assertNotFound();
        $this->assertDatabaseHas('location_user', ['id' => $assignment->id, 'role' => 'manager']);

        // cannot delete through wrong location
        $this->actingAs($owner)->delete(route('locations.users.destroy', [$locB, $assignment]))->assertNotFound();
        $this->assertDatabaseHas('location_user', ['id' => $assignment->id]);

        // delete through correct location
        $this->actingAs($owner)->delete(route('locations.users.destroy', [$locA, $assignment]))
            ->assertRedirect(route('locations.users.index', $locA));
        $this->assertDatabaseMissing('location_user', ['id' => $assignment->id]);
    }


    public function test_location_id_format_and_self_parent_validation(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner)->post('/locations', [
            'id' => 'Bad ID!', 'name' => 'X', 'type' => 'shop', 'active' => '1', 'sort' => '1',
        ])->assertSessionHasErrors('id');

        $shop = Location::create(['id' => 'shop-x', 'name' => 'Shop X', 'type' => 'shop', 'active' => true, 'sort' => 1]);
        $this->actingAs($owner)->put('/locations/'.$shop->id, [
            'name' => 'Shop X', 'type' => 'shop', 'parent_id' => $shop->id, 'active' => '1', 'sort' => '1',
        ])->assertSessionHasErrors('parent_id');
    }
    public function test_mobile_branches_api_reflects_active_shop_dark_locations(): void
    {
        // Mobile apps use /api/rpc/app_config -> OrderService::branches() (type dark/shop, active, sorted)
        Location::query()->delete();
        Location::create(['id' => 'shop-a', 'name' => 'Shop A', 'type' => 'shop', 'active' => true, 'sort' => 2]);
        Location::create(['id' => 'dark-a', 'name' => 'Dark A', 'type' => 'dark', 'active' => true, 'sort' => 1]);
        Location::create(['id' => 'shop-off', 'name' => 'Off', 'type' => 'shop', 'active' => false, 'sort' => 3]);
        Location::create(['id' => 'factory-1', 'name' => 'Factory', 'type' => 'factory', 'active' => true, 'sort' => 0]);

        $res = $this->postJson('/api/rpc/app_config', []);
        $res->assertOk();
        $branches = $res->json('branches');
        $ids = array_column($branches, 'id');
        $this->assertSame(['dark-a', 'shop-a'], $ids);
        $this->assertNotContains('shop-off', $ids);
        $this->assertNotContains('factory-1', $ids);
        $this->assertSame('Dark A', $branches[0]['name']);
        $this->assertArrayHasKey('fee', $branches[0]);
    }
}
