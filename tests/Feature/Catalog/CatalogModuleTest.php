<?php

namespace Tests\Feature\Catalog;

use App\Models\User;
use App\Modules\Catalog\Models\Family;
use App\Modules\Catalog\Models\Item;
use App\Modules\Catalog\Models\Price;
use App\Modules\Identity\Database\Seeders\IdentitySeeder;
use App\Modules\Organization\Database\Seeders\OrganizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CatalogModuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(IdentitySeeder::class);
        $this->seed(OrganizationSeeder::class);
    }

    private function owner(): User { return User::where('is_owner', true)->firstOrFail(); }
    private function makeUser(array $perms = []): User {
        $u = User::create(['name'=>'U'.uniqid(),'phone'=>'01'.random_int(100000000,999999999),'password'=>'password123','active'=>true]);
        foreach ($perms as $p) { \App\Modules\Identity\Models\Permission::firstOrCreate(['id'=>$p],['grp'=>'t','label'=>$p]); $u->permissions()->attach($p,['granted_by'=>$this->owner()->id]); }
        return $u->fresh();
    }

    public function test_items_page_requires_auth_and_permission(): void
    {
        $this->get('/items')->assertRedirect('/login');
        $user = $this->makeUser([]);
        $this->actingAs($user)->get('/items')->assertForbidden();
    }

    public function test_family_store_update_item_and_validation(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner)->post('/items/families', ['name' => 'ألبان', 'tag' => '#طازج'])->assertRedirect();
        $fam = Family::where('name','ألبان')->firstOrFail();
        $this->assertSame('طازج', $fam->tag);

        $this->actingAs($owner)->post('/items', [
            'name' => 'جبنة', 'family_id' => $fam->id, 'kind' => 'product', 'unit' => 'كجم',
            'sold_by' => 'weight', 'scale_plu' => '1234', 'shelf_days' => '7', 'tags' => 'ألبان, طازج',
            'barcodes' => '111,222', 'active' => '1',
        ])->assertRedirect(route('items.index'));
        $item = Item::where('name','جبنة')->firstOrFail();
        $this->assertSame('weight', $item->sold_by);
        $this->assertSame('1234', ltrim((string)$item->scale_plu, '0') ?: '0');
        $this->assertSame(7, (int)$item->shelf_days);
        $this->assertSame(['ألبان','طازج'], $item->tags);

        $this->actingAs($owner)->put('/items/'.$item->id, [
            'name' => 'جبنة قديمة', 'family_id' => $fam->id, 'kind' => 'product', 'unit' => 'قطعة',
            'sold_by' => 'piece', 'scale_plu' => '', 'shelf_days' => '', 'tags' => '', 'active' => '1',
        ])->assertRedirect(route('items.index'));
        $item->refresh();
        $this->assertSame('piece', $item->sold_by);
        $this->assertNull($item->scale_plu);
        $this->assertNull($item->tags);

        // validation
        $this->actingAs($owner)->post('/items', ['name' => '', 'kind' => 'bad', 'unit' => ''])
            ->assertSessionHasErrors(['name','kind','unit']);
        $this->actingAs($owner)->post('/items', ['name' => 'x', 'kind' => 'product', 'unit' => 'كجم', 'scale_plu' => 'ABC'])
            ->assertSessionHasErrors(['scale_plu']);
    }

    public function test_price_save_persists_and_mobile_menu_reflects_price(): void
    {
        $owner = $this->owner();
        $loc = \App\Modules\Organization\Models\Location::where('id','main')->firstOrFail();
        $item = Item::create(['name'=>'لبن','kind'=>'product','unit'=>'كجم','sold_by'=>'weight','active'=>true]);
        $this->actingAs($owner)->post('/prices', [
            'item_id'=>$item->id,'location_id'=>$loc->id,'channel'=>'app','price'=>'33.5',
        ])->assertRedirect();
        $this->assertDatabaseHas('prices', ['item_id'=>$item->id,'location_id'=>$loc->id,'channel'=>'app','price'=>33.50]);

        $menu = $this->postJson('/api/rpc/app_menu', ['p_loc' => $loc->id]);
        $menu->assertOk();
        $row = collect($menu->json())->firstWhere('item_id', $item->id);
        $this->assertNotNull($row);
        $this->assertSame(33.5, (float)$row['price']);
        $this->assertSame('weight', $row['sold_by']);
    }

    public function test_prices_page_and_permissions(): void
    {
        $this->get('/prices')->assertRedirect('/login');
        $user = $this->makeUser(['stock.view']);
        $this->actingAs($user)->get('/prices')->assertForbidden();
        $admin = $this->makeUser(['prices.edit','nav.prices']);
        $this->actingAs($admin)->get('/prices')->assertOk()->assertSee('أسعار');
        $this->actingAs($user)->post('/prices', [])->assertForbidden();
    }
}
