<?php

namespace Tests\Feature\Inventory;

use App\Models\User;
use App\Modules\Catalog\Models\Item;
use App\Modules\Identity\Database\Seeders\IdentitySeeder;
use App\Modules\Identity\Models\Permission;
use App\Modules\Inventory\Models\Box;
use App\Modules\Inventory\Models\StockMove;
use App\Modules\Organization\Database\Seeders\OrganizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryDeepWorkflowTest extends TestCase
{
    use RefreshDatabase;
    protected function setUp(): void { parent::setUp(); $this->seed(IdentitySeeder::class); $this->seed(OrganizationSeeder::class); }
    private function owner(): User { return User::where('is_owner', true)->firstOrFail(); }
    private function makeUser(array $perms = []): User {
        $u = User::create(['name'=>'U'.uniqid(),'phone'=>'01'.random_int(100000000,999999999),'password'=>'password123','active'=>true]);
        foreach ($perms as $p) { Permission::firstOrCreate(['id'=>$p],['grp'=>'t','label'=>$p]); $u->permissions()->attach($p,['granted_by'=>$this->owner()->id]); }
        return $u->fresh();
    }

    public function test_stock_adjust_validation_balance_and_export_workflow(): void
    {
        $owner = $this->owner();
        $item = Item::create(['name'=>'صنف مخزون','kind'=>'product','unit'=>'كجم','active'=>true]);

        $this->actingAs($owner)->post('/stock/adjust', [])->assertSessionHasErrors(['item_id','location_id','qty']);
        $this->actingAs($owner)->post('/stock/adjust', ['item_id'=>$item->id,'location_id'=>'main','qty'=>'abc'])->assertSessionHasErrors(['qty']);
        $this->assertDatabaseMissing('stock_moves', ['item_id'=>$item->id,'location_id'=>'main','kind'=>'adjust','reason'=>'تالف']);

        $this->actingAs($owner)->post('/stock/adjust', [
            'item_id'=>$item->id,'location_id'=>'main','qty'=>'-5','note'=>'تالف','override'=>'1'
        ])->assertRedirect();

        $this->assertDatabaseHas('stock_moves', ['item_id'=>$item->id,'location_id'=>'main','kind'=>'adjust','qty'=>-5,'reason'=>'تالف']);
        $bal = (float) StockMove::where('item_id',$item->id)->where('location_id','main')->sum('qty');
        $this->assertSame(-5.0, $bal);

        $this->actingAs($owner)->get('/stock')->assertOk()->assertSee('صنف مخزون');
        $export = $this->actingAs($owner)->get('/stock/export')->assertOk();
        $this->assertStringContainsString('text/csv', (string)$export->headers->get('content-type'));
        $content = $export->streamedContent();
        $this->assertStringContainsString('صنف مخزون', $content);
    }

    public function test_dispose_waste_and_donate_state_and_ledger(): void
    {
        $item = Item::create(['name'=>'علبة تست','kind'=>'product','unit'=>'قطعة','active'=>true]);
        $boxW = Box::create(['uid'=>'BW-1','item_id'=>$item->id,'location_id'=>'main','weight'=>2,'status'=>'stock']);
        $boxD = Box::create(['uid'=>'BD-1','item_id'=>$item->id,'location_id'=>'main','weight'=>3,'status'=>'stock']);

        $viewer = $this->makeUser(['stock.view','nav.dispose']);
        $this->actingAs($viewer)->post('/stock/dispose', ['location_id'=>'main','kind'=>'waste','boxes'=>(string)$boxW->sn,'reason'=>'تالف'])->assertForbidden();

        $wasteUser = $this->makeUser(['stock.waste','stock.view','nav.dispose']);
        $this->actingAs($wasteUser)->post('/stock/dispose', ['location_id'=>'main','kind'=>'waste','boxes'=>(string)$boxW->sn,'reason'=>'تالف'])->assertRedirect();
        $boxW->refresh();
        $this->assertSame('waste', $boxW->status);
        $this->assertDatabaseHas('stock_moves', ['box_sn'=>$boxW->sn,'kind'=>'waste','qty'=>-2,'location_id'=>'main']);
        $this->assertSame(-2.0, (float)StockMove::where('box_sn',$boxW->sn)->sum('qty'));

        $donateUser = $this->makeUser(['stock.donate','stock.view','nav.dispose']);
        $this->actingAs($donateUser)->post('/stock/dispose', ['location_id'=>'main','kind'=>'donate','boxes'=>(string)$boxD->sn,'reason'=>'تبرع'])->assertRedirect();
        $boxD->refresh();
        $this->assertSame('donate', $boxD->location_id);
        $this->assertNotSame('waste', $boxD->status);
        $this->assertDatabaseHas('stock_moves', ['box_sn'=>$boxD->sn,'kind'=>'donate','qty'=>-3,'location_id'=>'main']);
        $this->assertDatabaseHas('stock_moves', ['box_sn'=>$boxD->sn,'kind'=>'donate','qty'=>3,'location_id'=>'donate']);
        $this->assertSame(0.0, (float)StockMove::where('box_sn',$boxD->sn)->sum('qty'));

        $this->actingAs($wasteUser)->post('/stock/dispose', ['location_id'=>'main','kind'=>'waste','boxes'=>'999999','reason'=>'سبب'])->assertSessionHasErrors('boxes');
    }

    public function test_box_lookup_and_history_visible(): void
    {
        $owner = $this->owner();
        $item = Item::create(['name'=>'صنف علبة','kind'=>'product','unit'=>'كجم','active'=>true]);
        $box = Box::create(['uid'=>'BX-H','item_id'=>$item->id,'location_id'=>'main','weight'=>1.5,'status'=>'stock']);
        StockMove::create(['item_id'=>$item->id,'location_id'=>'main','qty'=>1.5,'box_sn'=>$box->sn,'kind'=>'adjust','reason'=>'seed','by'=>$owner->id]);

        $viewer = $this->makeUser(['stock.view','nav.boxes']);
        $resp = $this->actingAs($viewer)->get('/boxes?sn='.$box->sn)->assertOk();
        $resp->assertSee((string)$box->sn);
    }
}
