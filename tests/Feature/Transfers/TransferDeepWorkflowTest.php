<?php

namespace Tests\Feature\Transfers;

use App\Models\User;
use App\Modules\Catalog\Models\Item;
use App\Modules\Identity\Database\Seeders\IdentitySeeder;
use App\Modules\Identity\Models\Permission;
use App\Modules\Inventory\Models\Box;
use App\Modules\Inventory\Models\StockMove;
use App\Modules\Organization\Database\Seeders\OrganizationSeeder;
use App\Modules\Transfers\Models\Transfer;
use App\Modules\Transfers\Models\TransferBox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransferDeepWorkflowTest extends TestCase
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

    private function stockBox(string $loc = 'factory', float $weight = 10, string $name = 'صنف تحويل'): Box
    {
        $item = Item::create(['name'=>$name.' '.uniqid(), 'kind'=>'product', 'unit'=>'كرتونة', 'active'=>true]);
        $box = Box::create(['item_id'=>$item->id,'weight'=>$weight,'location_id'=>$loc,'status'=>'stock']);
        // seed opening stock move so balance reflects reality
        StockMove::create(['item_id'=>$item->id,'location_id'=>$loc,'qty'=>$weight,'kind'=>'adjust','reason'=>'seed','box_sn'=>$box->sn,'by'=>$this->owner()->id]);
        return $box;
    }

    public function test_create_transfer_validations_and_permissions(): void
    {
        $owner = $this->owner();
        $box = $this->stockBox('factory');

        $this->get('/transfers')->assertRedirect('/login');
        $noPerm = $this->makeUser([]);
        $this->actingAs($noPerm)->get('/transfers')->assertForbidden();
        $this->actingAs($noPerm)->post('/transfers', [])->assertForbidden();

        $viewer = $this->makeUser(['stock.view','nav.transfers']);
        $this->actingAs($viewer)->get('/transfers')->assertOk();
        $this->actingAs($viewer)->get('/transfers/create')->assertForbidden();

        $editor = $this->makeUser(['stock.edit','nav.transfers']);
        $this->actingAs($editor)->get('/transfers/create')->assertOk();

        // invalid payload
        $this->actingAs($owner)->post('/transfers', [])->assertSessionHasErrors(['from_loc','to_loc','boxes']);
        // same source/destination
        $this->actingAs($owner)->post('/transfers', ['from_loc'=>'factory','to_loc'=>'factory','boxes'=>(string)$box->sn])->assertSessionHasErrors('to_loc');
        $this->assertSame('stock', $box->fresh()->status);
        $this->assertSame(0, Transfer::count());
    }

    public function test_send_transfer_moves_boxes_to_transit_and_creates_out_moves_only(): void
    {
        $owner = $this->owner();
        $box1 = $this->stockBox('factory', 10);
        $box2 = $this->stockBox('factory', 5);

        $fromBefore = (float) StockMove::where('location_id','factory')->sum('qty');
        $toBefore = (float) StockMove::where('location_id','main')->sum('qty');

        $resp = $this->actingAs($owner)->post('/transfers', [
            'from_loc'=>'factory','to_loc'=>'main','boxes'=>$box1->sn.','.$box2->sn,'reason'=>'نقل','note'=>'ملاحظة'
        ]);
        $resp->assertRedirect();
        $transfer = Transfer::with('boxes')->firstOrFail();
        $this->assertStringContainsString('/transfers/'.$transfer->id, $resp->headers->get('Location'));

        $this->assertSame('transit', $transfer->status);
        $this->assertSame('factory', $transfer->from_loc);
        $this->assertSame('main', $transfer->to_loc);
        $this->assertCount(2, $transfer->boxes);
        $this->assertTrue($transfer->boxes->every(fn($tb)=>$tb->state==='sent'));

        $box1->refresh(); $box2->refresh();
        $this->assertSame('transit', $box1->status);
        $this->assertSame('transit', $box2->status);
        $this->assertSame('factory', $box1->location_id); // still at source location record until received? service does not change location on send

        $this->assertDatabaseHas('stock_moves', ['box_sn'=>$box1->sn,'location_id'=>'factory','qty'=>-10.0,'kind'=>'transfer','ref'=>'T'.$transfer->id]);
        $this->assertDatabaseHas('stock_moves', ['box_sn'=>$box2->sn,'location_id'=>'factory','qty'=>-5.0,'kind'=>'transfer','ref'=>'T'.$transfer->id]);
        $this->assertSame(0, StockMove::where('ref','T'.$transfer->id)->where('location_id','main')->count());

        $fromAfter = (float) StockMove::where('location_id','factory')->sum('qty');
        $toAfter = (float) StockMove::where('location_id','main')->sum('qty');
        $this->assertSame($fromBefore - 15.0, $fromAfter);
        $this->assertSame($toBefore, $toAfter);
    }

    public function test_receive_all_boxes_updates_destination_and_balances(): void
    {
        $owner = $this->owner();
        $box1 = $this->stockBox('factory', 10);
        $box2 = $this->stockBox('factory', 5);
        $this->actingAs($owner)->post('/transfers', ['from_loc'=>'factory','to_loc'=>'main','boxes'=>$box1->sn.','.$box2->sn])->assertRedirect();
        $transfer = Transfer::firstOrFail();

        $fromBeforeReceive = (float) StockMove::where('location_id','factory')->sum('qty');
        $toBeforeReceive = (float) StockMove::where('location_id','main')->sum('qty');

        $this->actingAs($owner)->post("/transfers/{$transfer->id}/receive", ['boxes'=>$box1->sn.','.$box2->sn])->assertRedirect();

        $transfer->refresh();
        $this->assertSame('received', $transfer->status);
        $this->assertNotNull($transfer->recv_at);
        $this->assertSame($owner->id, $transfer->recv_by);

        $box1->refresh(); $box2->refresh();
        $this->assertSame('stock', $box1->status);
        $this->assertSame('main', $box1->location_id);
        $this->assertSame('stock', $box2->status);
        $this->assertSame('main', $box2->location_id);

        $this->assertDatabaseHas('stock_moves', ['box_sn'=>$box1->sn,'location_id'=>'main','qty'=>10.0,'kind'=>'transfer','ref'=>'T'.$transfer->id]);
        $this->assertDatabaseHas('stock_moves', ['box_sn'=>$box2->sn,'location_id'=>'main','qty'=>5.0,'kind'=>'transfer','ref'=>'T'.$transfer->id]);

        // seed(+w) + send-out(-w) + receive-in(+w) = +w (box now in destination)
        $this->assertSame(10.0, (float)StockMove::where('box_sn',$box1->sn)->sum('qty'));
        $this->assertSame(5.0, (float)StockMove::where('box_sn',$box2->sn)->sum('qty'));

        $fromAfter = (float) StockMove::where('location_id','factory')->sum('qty');
        $toAfter = (float) StockMove::where('location_id','main')->sum('qty');
        $this->assertSame($fromBeforeReceive, $fromAfter); // no extra source move on receive
        $this->assertSame($toBeforeReceive + 15.0, $toAfter);
    }

    public function test_partial_receive_marks_missing_and_blocks_repeat_receive(): void
    {
        $owner = $this->owner();
        $box1 = $this->stockBox('factory', 10);
        $box2 = $this->stockBox('factory', 5);
        $this->actingAs($owner)->post('/transfers', ['from_loc'=>'factory','to_loc'=>'main','boxes'=>$box1->sn.','.$box2->sn])->assertRedirect();
        $transfer = Transfer::firstOrFail();

        $this->actingAs($owner)->post("/transfers/{$transfer->id}/receive", ['boxes'=>(string)$box1->sn])->assertRedirect();
        $transfer->refresh();
        $this->assertSame('received', $transfer->status); // marks transfer received; unscanned boxes become missing
        $this->assertSame('stock', $box1->fresh()->status);
        $this->assertSame('main', $box1->fresh()->location_id);
        $this->assertSame('missing', $box2->fresh()->status);
        $this->assertSame('factory', $box2->fresh()->location_id); // never moved to destination

        $this->assertSame('received', TransferBox::where('transfer_id',$transfer->id)->where('box_sn',$box1->sn)->value('state'));
        $this->assertSame('missing', TransferBox::where('transfer_id',$transfer->id)->where('box_sn',$box2->sn)->value('state'));

        $this->assertSame(1, StockMove::where('ref','T'.$transfer->id)->where('location_id','main')->where('box_sn',$box1->sn)->count());
        $this->assertSame(0, StockMove::where('ref','T'.$transfer->id)->where('location_id','main')->where('box_sn',$box2->sn)->count());
        // seed(+5) + send-out(-5) + no receive-in = 0 net (missing in transit, no double-count)
        $this->assertSame(0.0, (float)StockMove::where('box_sn',$box2->sn)->sum('qty'));

        $movesBeforeRepeat = StockMove::count();
        $this->actingAs($owner)->post("/transfers/{$transfer->id}/receive", ['boxes'=>$box1->sn.','.$box2->sn])->assertSessionHasErrors('boxes');
        $this->assertSame($movesBeforeRepeat, StockMove::count());
    }

    public function test_receive_rejects_unknown_or_foreign_box_and_keeps_state(): void
    {
        $owner = $this->owner();
        $box1 = $this->stockBox('factory', 10);
        $box2 = $this->stockBox('factory', 5);
        $foreign = $this->stockBox('factory', 7);
        $this->actingAs($owner)->post('/transfers', ['from_loc'=>'factory','to_loc'=>'main','boxes'=>$box1->sn.','.$box2->sn])->assertRedirect();
        $transfer = Transfer::firstOrFail();

        $movesBefore = StockMove::count();
        $this->actingAs($owner)->post("/transfers/{$transfer->id}/receive", ['boxes'=>$box1->sn.','.$foreign->sn])->assertSessionHasErrors('boxes');

        $transfer->refresh();
        $this->assertSame('transit', $transfer->status);
        $this->assertNull($transfer->recv_at);
        $this->assertSame('transit', $box1->fresh()->status);
        $this->assertSame('transit', $box2->fresh()->status);
        $this->assertSame('sent', TransferBox::where('transfer_id',$transfer->id)->where('box_sn',$box1->sn)->value('state'));
        $this->assertSame($movesBefore, StockMove::count());
    }

    public function test_send_rejects_unknown_wrong_location_already_transferred_and_duplicate_scan(): void
    {
        $owner = $this->owner();
        $boxMain = $this->stockBox('main', 3);
        $boxFactory = $this->stockBox('factory', 4);

        // box not in source location
        $this->actingAs($owner)->post('/transfers', ['from_loc'=>'factory','to_loc'=>'main','boxes'=>(string)$boxMain->sn])->assertSessionHasErrors('boxes');
        $this->assertSame(0, Transfer::count());

        // unknown sn
        $this->actingAs($owner)->post('/transfers', ['from_loc'=>'factory','to_loc'=>'main','boxes'=>'999999'])->assertSessionHasErrors('boxes');
        $this->assertSame(0, Transfer::count());

        // successful send
        $this->actingAs($owner)->post('/transfers', ['from_loc'=>'factory','to_loc'=>'main','boxes'=>$boxFactory->sn.','.$boxFactory->sn])->assertRedirect(); // duplicate in payload deduped
        $this->assertSame(1, Transfer::count());
        $transfer = Transfer::firstOrFail();
        $this->assertSame(1, TransferBox::where('transfer_id',$transfer->id)->count());
        $this->assertSame(1, StockMove::where('ref','T'.$transfer->id)->where('kind','transfer')->count());

        // already transferred/in-transit box cannot be sent again
        $this->actingAs($owner)->post('/transfers', ['from_loc'=>'factory','to_loc'=>'main','boxes'=>(string)$boxFactory->sn])->assertSessionHasErrors('boxes');
        $this->assertSame(1, Transfer::count());
    }

    public function test_resolve_missing_found_and_lost_updates_state_and_stock(): void
    {
        $owner = $this->owner();
        $box = $this->stockBox('factory', 8);
        $this->actingAs($owner)->post('/transfers', ['from_loc'=>'factory','to_loc'=>'main','boxes'=>(string)$box->sn])->assertRedirect();
        $transfer = Transfer::firstOrFail();
        $this->actingAs($owner)->post("/transfers/{$transfer->id}/receive", ['boxes'=>''])->assertRedirect(); // none scanned => missing
        $this->assertSame('missing', $box->fresh()->status);
        $this->assertSame('missing', TransferBox::where('transfer_id',$transfer->id)->where('box_sn',$box->sn)->value('state'));

        $missingBefore = (float)StockMove::where('box_sn',$box->sn)->sum('qty'); // seed(+8) + send-out(-8)
        $this->assertSame(0.0, $missingBefore);

        // found => moves to destination and stock move IN created
        $resolver = $this->makeUser(['stock.adjust','stock.view','nav.boxes']);
        $this->actingAs($resolver)->post('/boxes/resolve-missing', ['sn'=>$box->sn,'found'=>1,'note'=>'اتلقت'])->assertSessionHasNoErrors();
        $box->refresh();
        $this->assertSame('stock', $box->status);
        $this->assertSame('main', $box->location_id);
        $this->assertSame('found', TransferBox::where('transfer_id',$transfer->id)->where('box_sn',$box->sn)->value('state'));
        $this->assertDatabaseHas('stock_moves', ['box_sn'=>$box->sn,'location_id'=>'main','qty'=>8.0,'kind'=>'transfer','ref'=>'T'.$transfer->id]);
        // seed(+8) + send-out(-8) + found-in(+8) = +8 at destination (matches actual StockService::resolveMissing behavior)
        $this->assertSame(8.0, (float)StockMove::where('box_sn',$box->sn)->sum('qty'));

        // cannot resolve again as missing (state is found)
        $this->actingAs($resolver)->post('/boxes/resolve-missing', ['sn'=>$box->sn,'found'=>0,'note'=>'x'])->assertSessionHasErrors('box');
    }

    public function test_resolve_missing_lost_marks_waste_without_destination_in_move(): void
    {
        $owner = $this->owner();
        $box = $this->stockBox('factory', 6);
        $this->actingAs($owner)->post('/transfers', ['from_loc'=>'factory','to_loc'=>'main','boxes'=>(string)$box->sn])->assertRedirect();
        $transfer = Transfer::firstOrFail();
        $this->actingAs($owner)->post("/transfers/{$transfer->id}/receive", ['boxes'=>''])->assertRedirect();

        $movesBefore = StockMove::count();
        $resolver = $this->makeUser(['stock.adjust','stock.view','nav.boxes']);
        $this->actingAs($resolver)->post('/boxes/resolve-missing', ['sn'=>$box->sn,'found'=>0,'note'=>'ضاعت'])->assertSessionHasNoErrors();
        $box->refresh();
        $this->assertSame('waste', $box->status);
        $this->assertSame('factory', $box->location_id); // never arrived
        $this->assertSame('lost', TransferBox::where('transfer_id',$transfer->id)->where('box_sn',$box->sn)->value('state'));
        $this->assertSame($movesBefore, StockMove::count()); // no extra move; net remains 0 (seed + send-out)
        $this->assertSame(0.0, (float)StockMove::where('box_sn',$box->sn)->sum('qty'));
    }

    public function test_receive_unauthorized_and_show_page(): void
    {
        $owner = $this->owner();
        $box = $this->stockBox('factory', 5);
        $this->actingAs($owner)->post('/transfers', ['from_loc'=>'factory','to_loc'=>'main','boxes'=>(string)$box->sn])->assertRedirect();
        $transfer = Transfer::firstOrFail();

        $viewer = $this->makeUser(['stock.view','nav.transfers']);
        $this->actingAs($viewer)->get('/transfers/'.$transfer->id)->assertOk()->assertSee((string)$box->sn);
        $this->actingAs($viewer)->post('/transfers/'.$transfer->id.'/receive', ['boxes'=>(string)$box->sn])->assertForbidden();
        $this->assertSame('transit', $transfer->fresh()->status);

        $noPerm = $this->makeUser([]);
        $this->actingAs($noPerm)->get('/transfers/'.$transfer->id)->assertForbidden();
    }
}
