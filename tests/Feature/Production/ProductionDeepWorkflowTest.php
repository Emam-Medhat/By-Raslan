<?php

namespace Tests\Feature\Production;

use App\Models\User;
use App\Modules\Catalog\Models\Item;
use App\Modules\Identity\Database\Seeders\IdentitySeeder;
use App\Modules\Identity\Models\Permission;
use App\Modules\Inventory\Models\Box;
use App\Modules\Inventory\Models\StockMove;
use App\Modules\Organization\Database\Seeders\OrganizationSeeder;
use App\Modules\Production\Models\ItemRoute;
use App\Modules\Production\Models\ProdOrder;
use App\Modules\Production\Models\ProdStep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductionDeepWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(IdentitySeeder::class);
        $this->seed(OrganizationSeeder::class);
    }

    private function owner(): User { return User::where('is_owner', true)->firstOrFail(); }

    private function makeUser(array $perms = []): User
    {
        $u = User::create(['name'=>'U'.uniqid(),'phone'=>'01'.random_int(100000000,999999999),'password'=>'password123','active'=>true]);
        foreach ($perms as $p) { Permission::firstOrCreate(['id'=>$p],['grp'=>'t','label'=>$p]); $u->permissions()->attach($p,['granted_by'=>$this->owner()->id]); }
        return $u->fresh();
    }

    private function makeProduct(string $name = 'منتج اختبار', string $plu = '000111'): Item
    {
        return Item::create(['name'=>$name,'kind'=>'product','unit'=>'كجم','active'=>true,'scale_plu'=>$plu,'shelf_life_days'=>7]);
    }

    public function test_create_order_requires_route_validates_input_and_persists_steps(): void
    {
        $owner = $this->owner();
        $item = $this->makeProduct();

        // no route
        $this->actingAs($owner)->post('/production', ['item_id'=>$item->id,'qty'=>10])->assertSessionHasErrors('order');
        $this->assertSame(0, ProdOrder::count());

        // set route
        $this->actingAs($owner)->post("/production/items/{$item->id}/route", ['sections'=>['f-poultry','f-wrap']])
            ->assertSessionHasNoErrors();
        $this->assertSame(2, ItemRoute::where('item_id',$item->id)->where('ver',1)->count());

        // invalid inputs
        $this->actingAs($owner)->post('/production', [])->assertSessionHasErrors(['item_id','qty']);
        $this->actingAs($owner)->post('/production', ['item_id'=>$item->id,'qty'=>0])->assertSessionHasErrors(['qty']);
        $this->actingAs($owner)->post('/production', ['item_id'=>$item->id,'qty'=>-5])->assertSessionHasErrors(['qty']);
        $this->actingAs($owner)->post('/production', ['item_id'=>999999,'qty'=>5])->assertSessionHasErrors(['item_id']);
        $this->assertSame(0, ProdOrder::count());

        // valid create
        $this->actingAs($owner)->post('/production', ['item_id'=>$item->id,'qty'=>25.5,'due'=>now()->toDateString(),'note'=>'ملاحظة'])
            ->assertRedirect();
        $order = ProdOrder::with('steps')->firstOrFail();
        $this->assertSame('planned', $order->status);
        $this->assertSame(25.5, (float)$order->qty);
        $this->assertSame($item->id, $order->item_id);
        $this->assertCount(2, $order->steps);
        $this->assertSame(['f-poultry','f-wrap'], $order->steps->sortBy('step')->pluck('section_id')->values()->all());
        $this->assertTrue($order->steps->every(fn($s)=>$s->status==='waiting'));
    }

    public function test_step_sequence_start_finish_validation_and_invalid_transitions(): void
    {
        $owner = $this->owner();
        $item = $this->makeProduct();
        $this->actingAs($owner)->post("/production/items/{$item->id}/route", ['sections'=>['f-poultry','f-wrap']]);
        $this->actingAs($owner)->post('/production', ['item_id'=>$item->id,'qty'=>100]);
        $order = ProdOrder::firstOrFail();

        // cannot finish waiting step
        $this->actingAs($owner)->post("/production/{$order->id}/steps/1/finish", ['out_weight'=>90,'waste'=>10])
            ->assertSessionHasErrors('step');

        // cannot start step 2 before step 1 done
        $this->actingAs($owner)->post("/production/{$order->id}/steps/2/start", ['in_weight'=>100])
            ->assertSessionHasErrors('step');

        // invalid start weight
        $this->actingAs($owner)->post("/production/{$order->id}/steps/1/start", ['in_weight'=>0])->assertSessionHasErrors(['in_weight']);
        $this->actingAs($owner)->post("/production/{$order->id}/steps/1/start", ['in_weight'=>-1])->assertSessionHasErrors(['in_weight']);

        // start step 1
        StockMove::create([
            'item_id' => $item->id, 'location_id' => 'f-poultry', 'qty' => 100,
            'kind' => 'receive', 'ref' => 'SEED', 'by' => $owner->id,
        ]);
        $this->actingAs($owner)->post("/production/{$order->id}/steps/1/start", ['in_weight'=>100])->assertSessionHasNoErrors();
        $step1 = ProdStep::where('order_id',$order->id)->where('step',1)->firstOrFail();
        $this->assertSame('running', $step1->status);
        $this->assertSame(100.0, (float)$step1->in_weight);
        $this->assertSame('running', $order->fresh()->status);

        // cannot start again
        $this->actingAs($owner)->post("/production/{$order->id}/steps/1/start", ['in_weight'=>100])->assertSessionHasErrors('step');

        // invalid finish
        $this->actingAs($owner)->post("/production/{$order->id}/steps/1/finish", ['out_weight'=>0,'waste'=>0])->assertSessionHasErrors(['out_weight']);
        $this->actingAs($owner)->post("/production/{$order->id}/steps/1/finish", ['out_weight'=>-1,'waste'=>0])->assertSessionHasErrors(['out_weight']);
        // over in_weight + 5%
        $this->actingAs($owner)->post("/production/{$order->id}/steps/1/finish", ['out_weight'=>100,'waste'=>20])->assertSessionHasErrors('step');

        // finish step 1
        $this->actingAs($owner)->post("/production/{$order->id}/steps/1/finish", ['out_weight'=>90,'waste'=>10])->assertSessionHasNoErrors();
        $step1->refresh();
        $this->assertSame('done', $step1->status);
        $this->assertSame(90.0, (float)$step1->out_weight);
        $this->assertSame(10.0, (float)$step1->waste);
        $this->assertSame('running', $order->fresh()->status); // still has step 2

        // cannot finish again
        $this->actingAs($owner)->post("/production/{$order->id}/steps/1/finish", ['out_weight'=>90,'waste'=>10])->assertSessionHasErrors('step');
    }

    public function test_full_flow_packing_creates_boxes_stock_and_finishes_order(): void
    {
        $owner = $this->owner();
        $item = $this->makeProduct('منتج تغليف', '000222');
        $this->actingAs($owner)->post("/production/items/{$item->id}/route", ['sections'=>['f-poultry','f-wrap']])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post('/production', ['item_id'=>$item->id,'qty'=>100])->assertSessionHasNoErrors();
        $order = ProdOrder::with('steps')->firstOrFail();

        // Seed input stock at first section
        StockMove::create([
            'item_id' => $item->id, 'location_id' => 'f-poultry', 'qty' => 100,
            'kind' => 'receive', 'ref' => 'SEED', 'by' => $owner->id,
        ]);

        $this->actingAs($owner)->post("/production/{$order->id}/steps/1/start", ['in_weight'=>100])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post("/production/{$order->id}/steps/1/finish", ['out_weight'=>95,'waste'=>5])->assertSessionHasNoErrors();

        // pack box (legacy item|weight format supported by parser)
        $movesBefore = StockMove::count();
        $this->actingAs($owner)->post('/pack', ['code'=>$item->id.'|12.5', 'order_id'=>$order->id, 'location_id'=>'factory'])
            ->assertSessionHasNoErrors()->assertSessionHas('last_packed_box_sn');

        $box = Box::where('prod_order_id',$order->id)->firstOrFail();
        $this->assertSame($item->id, $box->item_id);
        $this->assertSame(12.5, (float)$box->weight);
        $this->assertSame('factory', $box->location_id);
        $this->assertSame('stock', $box->status);
        $this->assertNotNull($box->uid);
        $this->assertNotNull($box->expires_at);

        $this->assertSame($movesBefore + 1, StockMove::count());
        $this->assertDatabaseHas('stock_moves', [
            'item_id'=>$item->id,'location_id'=>'factory','qty'=>12.5,'kind'=>'pack','box_sn'=>$box->sn,'ref'=>'B'.$box->sn
        ]);
        $this->assertSame(12.5, (float)StockMove::where('item_id',$item->id)->where('location_id','factory')->sum('qty'));

        // finish packing closes running last step and order
        $this->actingAs($owner)->post('/pack/finish', ['order_id'=>$order->id])->assertSessionHasNoErrors();
        $order->refresh();
        $this->assertSame('done', $order->status);
        $lastStep = ProdStep::where('order_id',$order->id)->orderByDesc('step')->firstOrFail();
        $this->assertSame('done', $lastStep->status);
        $this->assertSame(12.5, (float)$lastStep->out_weight);
        $this->assertSame(82.5, (float)$lastStep->waste); // in_weight 95 - out 12.5

        // cannot pack after done
        $this->actingAs($owner)->post('/pack', ['code'=>$item->id.'|1.0', 'order_id'=>$order->id, 'location_id'=>'factory'])
            ->assertSessionHasErrors('pack');
        $this->assertSame(1, Box::where('prod_order_id',$order->id)->count());
    }

    public function test_pack_rejects_wrong_item_invalid_code_and_unauthorized(): void
    {
        $owner = $this->owner();
        $itemA = $this->makeProduct('منتج أ', '000333');
        $itemB = $this->makeProduct('منتج ب', '000444');
        $this->actingAs($owner)->post("/production/items/{$itemA->id}/route", ['sections'=>['f-wrap']]);
        $this->actingAs($owner)->post('/production', ['item_id'=>$itemA->id,'qty'=>10]);
        $order = ProdOrder::firstOrFail();

        // wrong item
        $this->actingAs($owner)->post('/pack', ['code'=>$itemB->id.'|1.0','order_id'=>$order->id,'location_id'=>'factory'])
            ->assertSessionHasErrors('pack');
        $this->assertSame(0, Box::count());
        $this->assertSame(0, StockMove::where('kind','pack')->count());

        // invalid code
        $this->actingAs($owner)->post('/pack', ['code'=>'BAD-CODE','order_id'=>$order->id,'location_id'=>'factory'])
            ->assertSessionHasErrors('pack');

        // unauthorized
        $noPerm = $this->makeUser([]);
        $this->actingAs($noPerm)->post('/pack', ['code'=>$itemA->id.'|1.0','order_id'=>$order->id,'location_id'=>'factory'])
            ->assertForbidden();
        $this->actingAs($noPerm)->get('/pack')->assertForbidden();

        // guest
        auth()->logout();
        $this->get('/production')->assertRedirect('/login');
        $this->post('/production', [])->assertRedirect('/login');
        $this->get('/pack')->assertRedirect('/login');
    }

    public function test_station_page_and_permissions(): void
    {
        $owner = $this->owner();
        $item = $this->makeProduct('منتج محطة', '000555');
        $this->actingAs($owner)->post("/production/items/{$item->id}/route", ['sections'=>['f-poultry']]);
        $this->actingAs($owner)->post('/production', ['item_id'=>$item->id,'qty'=>5]);

        $viewer = $this->makeUser(['prod.orders','nav.production_station']);
        $this->actingAs($viewer)->get('/production/station')->assertOk();
        $this->actingAs($viewer)->get('/production/station?room=f-poultry')->assertOk()->assertSee('منتج محطة');

        $noPerm = $this->makeUser([]);
        $this->actingAs($noPerm)->get('/production/station')->assertForbidden();
        $this->actingAs($noPerm)->post('/production/items/'.$item->id.'/route', ['sections'=>['f-poultry']])->assertForbidden();
    }
}
