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

class CatalogParityTest extends TestCase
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

    public function test_create_item_with_arm_persists_and_shows_in_list(): void
    {
        $this->actingAs($this->owner())->post('/items/families', ['name'=>'ألبان','arm'=>'rostos','tag'=>'#طازج'])->assertRedirect();
        $fam = Family::where('name','ألبان')->firstOrFail();
        $this->assertSame('rostos', $fam->arm);

        $this->actingAs($this->owner())->post('/items', [
            'name'=>'جبنة قريش','family_id'=>$fam->id,'arm'=>'market','kind'=>'product','unit'=>'كجم','sold_by'=>'weight',
            'scale_plu'=>'55','shelf_days'=>'10','tags'=>'طازج,ألبان','barcodes'=>'777','active'=>'1',
        ])->assertRedirect(route('items.index'));

        $item = Item::where('name','جبنة قريش')->with('family','barcodes')->firstOrFail();
        $this->assertSame('market', $item->arm);
        $this->assertSame($fam->id, $item->family_id);
        $this->assertSame('000055', (string) $item->scale_plu);
        $this->assertSame(10, (int) $item->shelf_days);
        $this->assertSame('weight', $item->sold_by);
        $this->assertEqualsCanonicalizing(['طازج','ألبان'], $item->tags ?? []);
        $this->assertEqualsCanonicalizing(['777'], $item->barcodes->pluck('code')->all());

        // displayed in list and arm filter works
        $res = $this->actingAs($this->owner())->get('/items?q=جبنة')->assertOk()->assertSee('جبنة قريش')->assertSee('ألبان')->assertSee('رسلان ماركت');
        $res->assertSee('market');

        $filtered = $this->actingAs($this->owner())->get('/items?arm=market')->assertOk();
        $filtered->assertSee('جبنة قريش');
        $filtered->assertDontSee('لبن');
    }

    public function test_edit_item_updates_database_values(): void
    {
        $fam = Family::create(['name'=>'مخبوزات','arm'=>'oricci']);
        $item = Item::create(['name'=>'كزبرة','family_id'=>$fam->id,'arm'=>'rostos','kind'=>'product','unit'=>'كجم','sold_by'=>'weight','scale_plu'=>'111','shelf_days'=>5,'active'=>true]);

        $this->actingAs($this->owner())->put('/items/'.$item->id, [
            'name'=>'كزبرة طازجة','family_id'=>$fam->id,'arm'=>'market','kind'=>'product','unit'=>'قطعة','sold_by'=>'piece',
            'scale_plu'=>'','shelf_days'=>'','tags'=>'','barcodes'=>'888','active'=>'1',
        ])->assertRedirect(route('items.index'));

        $item->refresh()->load('barcodes');
        $this->assertSame('كزبرة طازجة', $item->name);
        $this->assertSame('market', $item->arm);
        $this->assertSame('piece', $item->sold_by);
        $this->assertSame('قطعة', $item->unit);
        $this->assertNull($item->scale_plu);
        $this->assertNull($item->shelf_days);
        $this->assertNull($item->tags);
        $this->assertEquals(['888'], $item->barcodes->pluck('code')->all());
    }

    public function test_create_and_edit_family_with_arm_and_parent(): void
    {
        $main = Family::create(['name'=>'ألبان','arm'=>'rostos']);
        $child = Family::create(['name'=>'جبن','parent_id'=>$main->id,'arm'=>'market']);

        // edit child: rename, change arm, reparent to null
        $this->actingAs($this->owner())->put('/families/'.$child->id, [
            'name'=>'جبن أبيض','parent_id'=>'','arm'=>'rostos','tag'=>'#طازج',
        ])->assertRedirect();
        $child->refresh();
        $this->assertSame('جبن أبيض', $child->name);
        $this->assertSame('rostos', $child->arm);
        $this->assertNull($child->parent_id);
        $this->assertSame('طازج', $child->tag);

        // edit page renders
        $this->actingAs($this->owner())->get('/families/'.$child->id.'/edit')->assertOk()->assertSee('جبن أبيض');
    }

    public function test_family_parent_cycle_is_rejected(): void
    {
        $a = Family::create(['name'=>'أ']);
        $b = Family::create(['name'=>'ب','parent_id'=>$a->id]);
        Family::create(['name'=>'ج','parent_id'=>$b->id]);

        // reparent A under C creates a cycle A <- B <- C <- A
        $this->actingAs($this->owner())->put('/families/'.$a->id, [
            'name'=>'أ','parent_id'=>Family::where('name','ج')->value('id'),'arm'=>null,'tag'=>null,
        ])->assertSessionHasErrors('parent_id');

        // self parent rejected
        $this->actingAs($this->owner())->put('/families/'.$b->id, [
            'name'=>'ب','parent_id'=>$b->id,'arm'=>null,'tag'=>null,
        ])->assertSessionHasErrors('parent_id');

        // valid reparent still works
        $this->actingAs($this->owner())->put('/families/'.$b->id, [
            'name'=>'ب','parent_id'=>'','arm'=>null,'tag'=>null,
        ])->assertRedirect();
        $b->refresh();
        $this->assertNull($b->parent_id);
    }

    public function test_invalid_arm_rejected_on_item_and_family(): void
    {
        $this->actingAs($this->owner())->post('/items', [
            'name'=>'س','kind'=>'product','unit'=>'كجم','arm'=>'kenya','active'=>'1',
        ])->assertSessionHasErrors('arm');

        $this->actingAs($this->owner())->post('/items/families', [
            'name'=>'ع','arm'=>'kenya',
        ])->assertSessionHasErrors('arm');
    }

    public function test_app_menu_returns_family_arm_and_price_fields(): void
    {
        $owner = $this->owner();
        $loc = Location::where('id','main')->firstOrFail();
        $fam = Family::create(['name'=>'ألبان','arm'=>'rostos']);
        $item = Item::create(['name'=>'زبادي','family_id'=>$fam->id,'arm'=>'market','kind'=>'product','unit'=>'كوب','sold_by'=>'weight','active'=>true]);
        Price::create(['item_id'=>$item->id,'location_id'=>$loc->id,'channel'=>'app','price'=>'22.50']);

        $menu = $this->postJson('/api/rpc/app_menu', ['p_loc'=>$loc->id])->assertOk()->json();
        $row = collect($menu)->firstWhere('item_id', $item->id);
        $this->assertNotNull($row);
        $this->assertSame('زبادي', $row['name']);
        $this->assertSame('ألبان', $row['family']);
        $this->assertSame('ألبان', $row['brand']);
        $this->assertSame('market', $row['arm']);
        $this->assertSame('weight', $row['sold_by']);
        $this->assertSame('كوب', $row['unit']);
        $this->assertSame(22.5, (float) $row['price']);
        $this->assertSame(9999, (int) $row['available']);
    }

    public function test_update_price_persists_and_reflects_in_mobile_menu(): void
    {
        $owner = $this->owner();
        $loc = Location::where('id','main')->firstOrFail();
        $item = Item::create(['name'=>'لبن','kind'=>'product','unit'=>'كجم','sold_by'=>'weight','active'=>true]);

        $this->actingAs($owner)->post('/prices', [
            'item_id'=>$item->id,'location_id'=>$loc->id,'channel'=>'app','price'=>'40',
        ])->assertRedirect();
        $this->assertDatabaseHas('prices', ['item_id'=>$item->id,'location_id'=>$loc->id,'channel'=>'app','price'=>40.00]);
        $this->assertDatabaseHas('price_log', ['item_id'=>$item->id,'new_price'=>40.00]);

        $menu = $this->postJson('/api/rpc/app_menu', ['p_loc'=>$loc->id])->assertOk()->json();
        $row = collect($menu)->firstWhere('item_id', $item->id);
        $this->assertNotNull($row);
        $this->assertSame(40.0, (float) $row['price']);

        // change price
        $this->actingAs($owner)->post('/prices', [
            'item_id'=>$item->id,'location_id'=>$loc->id,'channel'=>'app','price'=>'45.75',
        ])->assertRedirect();
        $this->assertEquals(45.75, (float) Price::where(['item_id'=>$item->id,'location_id'=>$loc->id,'channel'=>'app'])->value('price'));
        $this->assertSame(2, PriceLog::where('item_id',$item->id)->count());

        $menu2 = $this->postJson('/api/rpc/app_menu', ['p_loc'=>$loc->id])->assertOk()->json();
        $row2 = collect($menu2)->firstWhere('item_id', $item->id);
        $this->assertSame(45.75, (float) $row2['price']);
    }

    public function test_search_filter_sort_and_deactivation(): void
    {
        $i1 = Item::create(['name'=>'جبنة رومي','kind'=>'product','unit'=>'كجم','active'=>true,'scale_plu'=>'000100']);
        $i1->barcodes()->create(['code'=>'111222333']);
        Item::create(['name'=>'لبن','kind'=>'product','unit'=>'لتر','active'=>true]);
        $inactive = Item::create(['name'=>'جبنة عتيقة','kind'=>'product','unit'=>'كجم','active'=>false]);

        $viewer = $this->makeUser(['stock.view','nav.items']);
        $this->actingAs($viewer)->get('/items?q=جبنة')->assertOk()->assertSee('جبنة رومي')->assertDontSee('لبن');
        $this->actingAs($viewer)->get('/items?q=111222333')->assertOk()->assertSee('جبنة رومي');
        $this->actingAs($viewer)->get('/items?q=100')->assertOk()->assertSee('جبنة رومي');
        // inactive item still in admin list (list shows all), but not in mobile menu
        $this->actingAs($viewer)->get('/items')->assertOk()->assertSee('جبنة عتيقة');

        $loc = Location::where('id','main')->firstOrFail();
        Price::create(['item_id'=>$inactive->id,'location_id'=>$loc->id,'channel'=>'app','price'=>9]);
        $menu = $this->postJson('/api/rpc/app_menu', ['p_loc'=>$loc->id])->assertOk()->json();
        $this->assertNotContains($inactive->id, collect($menu)->pluck('item_id')->all());
    }

    public function test_unauthorized_and_permission_boundaries(): void
    {
        $viewer = $this->makeUser(['stock.view','nav.items']);
        $editor = $this->makeUser(['items.edit','stock.view','nav.items']);
        $priceEditor = $this->makeUser(['prices.edit','nav.prices']);

        // family create/edit requires items.edit
        $this->actingAs($viewer)->post('/items/families', ['name'=>'س'])->assertForbidden();
        $this->actingAs($editor)->post('/items/families', ['name'=>'ألبان','tag'=>'#ط'])->assertRedirect();

        // item edit requires items.edit
        $item = Item::create(['name'=>'س','kind'=>'product','unit'=>'كجم']);
        $this->actingAs($viewer)->get('/items/'.$item->id.'/edit')->assertForbidden();
        $this->actingAs($editor)->get('/items/'.$item->id.'/edit')->assertOk();

        // family edit requires items.edit
        $fam = Family::create(['name'=>'ف']);
        $this->actingAs($viewer)->get('/families/'.$fam->id.'/edit')->assertForbidden();
        $this->actingAs($editor)->get('/families/'.$fam->id.'/edit')->assertOk();

        // prices require prices.edit
        $this->actingAs($viewer)->get('/prices')->assertForbidden();
        $this->actingAs($priceEditor)->get('/prices')->assertOk();
    }
}
