<?php

namespace Tests\Feature\Catalog;

use App\Models\User;
use App\Modules\Catalog\Models\Family;
use App\Modules\Catalog\Models\Item;
use App\Modules\Catalog\Models\Price;
use App\Modules\Identity\Database\Seeders\IdentitySeeder;
use App\Modules\Identity\Models\Permission;
use App\Modules\Organization\Database\Seeders\OrganizationSeeder;
use App\Modules\Organization\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CatalogDeepWorkflowTest extends TestCase
{
    use RefreshDatabase;
    protected function setUp(): void { parent::setUp(); $this->seed(IdentitySeeder::class); $this->seed(OrganizationSeeder::class); }
    private function owner(): User { return User::where('is_owner', true)->firstOrFail(); }
    private function makeUser(array $perms = []): User {
        $u = User::create(['name'=>'U'.uniqid(),'phone'=>'01'.random_int(100000000,999999999),'password'=>'password123','active'=>true]);
        foreach ($perms as $p) { Permission::firstOrCreate(['id'=>$p],['grp'=>'t','label'=>$p]); $u->permissions()->attach($p,['granted_by'=>$this->owner()->id]); }
        return $u->fresh();
    }

    public function test_items_search_by_name_barcode_plu_and_permissions(): void
    {
        $owner = $this->owner();
        $item = Item::create(['name'=>'جبنة رومي','kind'=>'product','unit'=>'كجم','active'=>true,'scale_plu'=>'000777']);
        $item->barcodes()->create(['code'=>'123456789']);
        $other = Item::create(['name'=>'لبن','kind'=>'product','unit'=>'لتر','active'=>true]);

        $viewer = $this->makeUser(['stock.view','nav.items']);
        $this->actingAs($viewer)->get('/items?q=جبنة')->assertOk()->assertSee('جبنة رومي')->assertDontSee('لبن');
        $this->actingAs($viewer)->get('/items?q=123456789')->assertOk()->assertSee('جبنة رومي');
        $this->actingAs($viewer)->get('/items?q=777')->assertOk()->assertSee('جبنة رومي');

        // edit requires items.edit
        $this->actingAs($viewer)->get('/items/'.$item->id.'/edit')->assertForbidden();
        $editor = $this->makeUser(['items.edit','stock.view','nav.items']);
        $this->actingAs($editor)->get('/items/'.$item->id.'/edit')->assertOk()->assertSee('جبنة رومي');
        $this->actingAs($editor)->put('/items/'.$item->id, [
            'name'=>'جبنة رومي قديم','kind'=>'product','unit'=>'كجم','sold_by'=>'weight','active'=>'1','barcodes'=>'123456789,999'
        ])->assertRedirect(route('items.index'));
        $item->refresh()->load('barcodes');
        $this->assertSame('جبنة رومي قديم', $item->name);
        $this->assertEqualsCanonicalizing(['123456789','999'], $item->barcodes->pluck('code')->all());
    }

    public function test_app_menu_only_returns_active_items_with_app_channel_price_for_location(): void
    {
        $owner = $this->owner();
        $loc = Location::where('id','main')->firstOrFail();
        $otherLoc = Location::create(['id'=>'branch-x','name'=>'X','type'=>'shop','active'=>true,'sort'=>9]);

        $active = Item::create(['name'=>'نشط','kind'=>'product','unit'=>'كجم','sold_by'=>'weight','active'=>true]);
        $inactive = Item::create(['name'=>'موقوف','kind'=>'product','unit'=>'كجم','sold_by'=>'weight','active'=>false]);
        $noPrice = Item::create(['name'=>'بلا سعر','kind'=>'product','unit'=>'كجم','sold_by'=>'weight','active'=>true]);

        Price::create(['item_id'=>$active->id,'location_id'=>$loc->id,'channel'=>'app','price'=>10]);
        Price::create(['item_id'=>$active->id,'location_id'=>$loc->id,'channel'=>'direct','price'=>9]); // should not be used by app menu
        Price::create(['item_id'=>$inactive->id,'location_id'=>$loc->id,'channel'=>'app','price'=>20]);
        Price::create(['item_id'=>$noPrice->id,'location_id'=>$otherLoc->id,'channel'=>'app','price'=>30]);

        $menu = $this->postJson('/api/rpc/app_menu', ['p_loc'=>$loc->id])->assertOk()->json();
        $ids = collect($menu)->pluck('item_id')->all();
        $this->assertContains($active->id, $ids);
        $this->assertNotContains($inactive->id, $ids);
        $this->assertNotContains($noPrice->id, $ids); // no app price for this location
        $row = collect($menu)->firstWhere('item_id', $active->id);
        $this->assertSame(10.0, (float)$row['price']);
    }

    public function test_prices_page_is_scoped_to_authorized_user_and_save_validation(): void
    {
        $owner = $this->owner();
        $viewer = $this->makeUser(['stock.view','nav.prices']); // nav but no prices.edit
        $this->actingAs($viewer)->get('/prices')->assertForbidden();
        $editor = $this->makeUser(['prices.edit','nav.prices']);
        $this->actingAs($editor)->get('/prices')->assertOk();

        $item = Item::create(['name'=>'سعر','kind'=>'product','unit'=>'كجم','active'=>true]);
        $loc = Location::where('id','main')->firstOrFail();
        // missing fields
        $this->actingAs($editor)->post('/prices', [])->assertSessionHasErrors(['item_id','location_id','channel','price']);
        // invalid channel
        $this->actingAs($editor)->post('/prices', ['item_id'=>$item->id,'location_id'=>$loc->id,'channel'=>'web','price'=>5])->assertSessionHasErrors('channel');
        // negative
        $this->actingAs($editor)->post('/prices', ['item_id'=>$item->id,'location_id'=>$loc->id,'channel'=>'direct','price'=>-1])->assertSessionHasErrors('price');

        // valid save creates log
        $this->actingAs($editor)->post('/prices', ['item_id'=>$item->id,'location_id'=>$loc->id,'channel'=>'direct','price'=>12])->assertRedirect();
        $this->assertDatabaseHas('prices', ['item_id'=>$item->id,'location_id'=>$loc->id,'channel'=>'direct','price'=>12.00]);
        $this->assertDatabaseHas('price_log', ['item_id'=>$item->id,'new_price'=>12.00]);

        // same value should not create duplicate log entry
        $this->actingAs($editor)->post('/prices', ['item_id'=>$item->id,'location_id'=>$loc->id,'channel'=>'direct','price'=>12])->assertRedirect();
        $this->assertSame(1, \App\Modules\Catalog\Models\PriceLog::where('item_id',$item->id)->where('new_price',12.00)->count());
    }
}
