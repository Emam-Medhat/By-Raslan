<?php

namespace Tests\Feature\Catalog;

use App\Models\User;
use App\Modules\Catalog\Models\Family;
use App\Modules\Catalog\Models\Item;
use App\Modules\Catalog\Models\Price;
use App\Modules\Catalog\Models\PriceLog;
use App\Modules\Identity\Database\Seeders\IdentitySeeder;
use App\Modules\Identity\Models\Permission;
use App\Modules\Organization\Database\Seeders\OrganizationSeeder;
use App\Modules\Organization\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CatalogWorkflowTest extends TestCase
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
        foreach ($perms as $p) { Permission::firstOrCreate(['id'=>$p],['grp'=>'t','label'=>$p]); $u->permissions()->attach($p,['granted_by'=>$this->owner()->id]); }
        return $u->fresh();
    }

    public function test_full_item_family_barcode_price_menu_workflow(): void
    {
        $owner = $this->owner();
        $loc = Location::where('id','main')->firstOrFail();

        // family
        $this->actingAs($owner)->post('/items/families', ['name'=>'لحوم','tag'=>'#طازج'])->assertRedirect();
        $fam = Family::where('name','لحوم')->firstOrFail();
        $this->assertSame('طازج', $fam->tag);

        // create item
        $this->actingAs($owner)->post('/items', [
            'name'=>'كفتة','family_id'=>$fam->id,'kind'=>'product','unit'=>'كجم','sold_by'=>'weight',
            'scale_plu'=>'1234','shelf_days'=>'3','tags'=>'لحوم, مشوي','barcodes'=>'9001,9002','active'=>'1',
        ])->assertRedirect(route('items.index'));
        $item = Item::where('name','كفتة')->with('barcodes')->firstOrFail();
        $this->assertSame($fam->id, $item->family_id);
        $this->assertSame('weight', $item->sold_by);
        $this->assertSame(3, (int)$item->shelf_days);
        $this->assertEqualsCanonicalizing(['لحوم','مشوي'], $item->tags ?? []);
        $this->assertEqualsCanonicalizing(['9001','9002'], $item->barcodes->pluck('code')->all());
        $this->assertSame('001234', (string)$item->scale_plu); // normalized

        // edit page renders
        $this->actingAs($owner)->get('/items/'.$item->id.'/edit')->assertOk()->assertSee('كفتة');

        // update item - change sold_by/barcodes/tags/active
        $this->actingAs($owner)->put('/items/'.$item->id, [
            'name'=>'كفتة مخصوص','family_id'=>$fam->id,'kind'=>'product','unit'=>'قطعة','sold_by'=>'piece',
            'scale_plu'=>'','shelf_days'=>'','tags'=>'','barcodes'=>'9003','active'=>'1',
        ])->assertRedirect(route('items.index'));
        $item->refresh()->load('barcodes');
        $this->assertSame('كفتة مخصوص', $item->name);
        $this->assertSame('piece', $item->sold_by);
        $this->assertNull($item->scale_plu);
        $this->assertNull($item->shelf_days);
        $this->assertNull($item->tags);
        $this->assertEquals(['9003'], $item->barcodes->pluck('code')->all());

        // set app price
        $this->actingAs($owner)->post('/prices', [
            'item_id'=>$item->id,'location_id'=>$loc->id,'channel'=>'app','price'=>'55.5',
        ])->assertRedirect();
        $this->assertDatabaseHas('prices', ['item_id'=>$item->id,'location_id'=>$loc->id,'channel'=>'app']);
        $this->assertEquals(55.5, (float)Price::where(['item_id'=>$item->id,'location_id'=>$loc->id,'channel'=>'app'])->value('price'));
        $this->assertDatabaseHas('price_log', ['item_id'=>$item->id,'new_price'=>55.50]);

        // update price logs change
        $this->actingAs($owner)->post('/prices', [
            'item_id'=>$item->id,'location_id'=>$loc->id,'channel'=>'app','price'=>'60',
        ])->assertRedirect();
        $this->assertEquals(60.0, (float)Price::where(['item_id'=>$item->id,'location_id'=>$loc->id,'channel'=>'app'])->value('price'));
        $this->assertSame(2, PriceLog::where('item_id',$item->id)->count());

        // mobile menu reflects (both apps use /api/rpc/app_menu)
        $menu = $this->postJson('/api/rpc/app_menu', ['p_loc'=>$loc->id])->assertOk()->json();
        $row = collect($menu)->firstWhere('item_id', $item->id);
        $this->assertNotNull($row);
        $this->assertSame(60.0, (float)$row['price']);
        $this->assertSame('piece', $row['sold_by']);
        $this->assertSame('كفتة مخصوص', $row['name']);

        // inactive item disappears from mobile menu
        $this->actingAs($owner)->put('/items/'.$item->id, [
            'name'=>'كفتة مخصوص','family_id'=>$fam->id,'kind'=>'product','unit'=>'قطعة','sold_by'=>'piece',
            'scale_plu'=>'','shelf_days'=>'','tags'=>'','barcodes'=>'9003','active'=>'0',
        ])->assertRedirect();
        $menu2 = $this->postJson('/api/rpc/app_menu', ['p_loc'=>$loc->id])->assertOk()->json();
        $this->assertNull(collect($menu2)->firstWhere('item_id', $item->id));
    }

    public function test_duplicate_scale_plu_rejected_and_permissions_enforced(): void
    {
        $owner = $this->owner();
        Item::create(['name'=>'A','kind'=>'product','unit'=>'كجم','active'=>true,'scale_plu'=>'001234']);
        $this->actingAs($owner)->post('/items', [
            'name'=>'B','kind'=>'product','unit'=>'كجم','scale_plu'=>'1234','active'=>'1'
        ])->assertSessionHasErrors('scale_plu');

        $viewer = $this->makeUser(['stock.view','nav.items']);
        $this->actingAs($viewer)->get('/items')->assertOk();
        $this->actingAs($viewer)->post('/items', ['name'=>'X','kind'=>'product','unit'=>'كجم'])->assertForbidden();
        $this->actingAs($viewer)->post('/prices', [])->assertForbidden();
    }

    public function test_price_validation_and_unauthorized(): void
    {
        $owner = $this->owner();
        $item = Item::create(['name'=>'X','kind'=>'product','unit'=>'كجم','active'=>true]);
        $loc = Location::where('id','main')->firstOrFail();
        $this->actingAs($owner)->post('/prices', ['item_id'=>$item->id,'location_id'=>$loc->id,'channel'=>'bad','price'=>1])->assertSessionHasErrors('channel');
        $this->actingAs($owner)->post('/prices', ['item_id'=>$item->id,'location_id'=>$loc->id,'channel'=>'app','price'=>-1])->assertSessionHasErrors('price');
        $this->actingAs($owner)->post('/prices', ['item_id'=>99999,'location_id'=>$loc->id,'channel'=>'app','price'=>1])->assertSessionHasErrors('item_id');

        // guest
        auth()->logout();
        $this->get('/prices')->assertRedirect('/login');
        $this->post('/prices', [])->assertRedirect('/login');
    }
}
