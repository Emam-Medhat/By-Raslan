<?php

namespace Tests\Feature\Trips;

use App\Models\User;
use App\Modules\Catalog\Models\Item;
use App\Modules\Identity\Database\Seeders\IdentitySeeder;
use App\Modules\Identity\Models\Permission;
use App\Modules\Inventory\Models\Box;
use App\Modules\Inventory\Models\StockMove;
use App\Modules\Organization\Database\Seeders\OrganizationSeeder;
use App\Modules\Transfers\Models\Transfer;
use App\Modules\Transfers\Models\TransferBox;
use App\Modules\Trips\Models\Crate;
use App\Modules\Trips\Models\Trip;
use App\Modules\Trips\Models\TripBox;
use App\Modules\Trips\Models\TripCrate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TripDeepWorkflowTest extends TestCase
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

    private function factoryBox(float $weight = 10, array $overrides = []): Box
    {
        $item = Item::create(['name'=>'صنف رحلة '.uniqid(),'kind'=>'product','unit'=>'كجم','active'=>true]);
        $box = Box::create(array_merge([
            'item_id'=>$item->id,'weight'=>$weight,'location_id'=>'factory','status'=>'stock','expires_at'=>now()->addDays(5),
        ], $overrides));
        StockMove::create(['item_id'=>$item->id,'location_id'=>'factory','qty'=>$weight,'kind'=>'adjust','reason'=>'seed','box_sn'=>$box->sn,'by'=>$this->owner()->id]);
        return $box;
    }

    public function test_trip_permissions_and_validation(): void
    {
        $this->get('/trips')->assertRedirect('/login');
        $noNav = $this->makeUser(['nav.dashboard']); // has nav but not trips
        $this->actingAs($noNav)->get('/trips')->assertForbidden();

        $viewer = $this->makeUser(['trips.load','nav.trips']);
        $this->actingAs($viewer)->get('/trips')->assertOk();
        $this->actingAs($viewer)->get('/trips/create')->assertOk();
        $this->actingAs($viewer)->get('/crates')->assertForbidden(); // crates require settings.edit

        $this->actingAs($this->owner())->post('/trips', [])->assertSessionHasErrors(['truck']);
        $this->actingAs($this->owner())->post('/trips', ['truck'=>'عربية 1','driver'=>'سائق'])->assertRedirect();
        $trip = Trip::firstOrFail();
        $this->assertSame('loading', $trip->status);
        $this->assertSame('عربية 1', $trip->truck);
        $this->assertSame('سائق', $trip->driver);
    }

    public function test_crate_open_validation_and_destination_rules(): void
    {
        $owner = $this->owner();
        $trip = Trip::create(['no'=>1,'truck'=>'t','status'=>'loading','created_by'=>$owner->id]);
        Crate::create(['id'=>'CR-X1','active'=>true]);
        Crate::create(['id'=>'CR-OFF','active'=>false]);

        // unknown/inactive crate (unknown fails validation; inactive is business rule)
        $this->actingAs($owner)->post("/trips/{$trip->id}/crates", ['crate_id'=>'CR-MISSING','to_loc'=>'main'])->assertSessionHasErrors('crate_id');
        $this->actingAs($owner)->post("/trips/{$trip->id}/crates", ['crate_id'=>'CR-OFF','to_loc'=>'main'])->assertSessionHasErrors('crate');

        // invalid destination
        $this->actingAs($owner)->post("/trips/{$trip->id}/crates", ['crate_id'=>'CR-X1','to_loc'=>'nope'])->assertSessionHasErrors(['to_loc']);

        // open without destination returns null/error-like state in service but route passes nullable; first open needs to_loc
        $this->actingAs($owner)->post("/trips/{$trip->id}/crates", ['crate_id'=>'CR-X1','to_loc'=>'main'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('trip_crates', ['trip_id'=>$trip->id,'crate_id'=>'CR-X1','to_loc'=>'main']);

        // cannot change destination
        $this->actingAs($owner)->post("/trips/{$trip->id}/crates", ['crate_id'=>'CR-X1','to_loc'=>'agamy'])->assertSessionHasErrors('crate');

        // reopening same crate same/no destination is ok
        $this->actingAs($owner)->post("/trips/{$trip->id}/crates", ['crate_id'=>'CR-X1','to_loc'=>'main'])->assertSessionHasNoErrors();
    }

    public function test_load_box_happy_path_and_invalid_cases(): void
    {
        $owner = $this->owner();
        $trip = Trip::create(['no'=>2,'truck'=>'t','status'=>'loading','created_by'=>$owner->id]);
        Crate::create(['id'=>'CR-L1','active'=>true]);
        $this->actingAs($owner)->post("/trips/{$trip->id}/crates", ['crate_id'=>'CR-L1','to_loc'=>'main'])->assertSessionHasNoErrors();

        $box = $this->factoryBox(7);
        // unknown box
        $this->actingAs($owner)->post("/trips/{$trip->id}/load", ['crate_id'=>'CR-L1','box_sn'=>999999])->assertSessionHasErrors('box');
        // wrong crate not opened
        Crate::create(['id'=>'CR-L2','active'=>true]);
        $this->actingAs($owner)->post("/trips/{$trip->id}/load", ['crate_id'=>'CR-L2','box_sn'=>$box->sn])->assertSessionHasErrors('box');

        // load ok
        $this->actingAs($owner)->post("/trips/{$trip->id}/load", ['crate_id'=>'CR-L1','box_sn'=>$box->sn])->assertSessionHasNoErrors();
        $box->refresh();
        $this->assertSame('loaded', $box->status);
        $this->assertSame('CR-L1', $box->crate);
        $this->assertDatabaseHas('trip_boxes', ['trip_id'=>$trip->id,'crate_id'=>'CR-L1','box_sn'=>$box->sn,'removed'=>0]);

        // duplicate/already loaded
        $this->actingAs($owner)->post("/trips/{$trip->id}/load", ['crate_id'=>'CR-L1','box_sn'=>$box->sn])->assertSessionHasErrors('box');

        // wrong location box
        $other = $this->factoryBox(3, ['location_id'=>'main']);
        $this->actingAs($owner)->post("/trips/{$trip->id}/load", ['crate_id'=>'CR-L1','box_sn'=>$other->sn])->assertSessionHasErrors('box');

        // expired/near-expiry box
        $exp = $this->factoryBox(2, ['expires_at'=>now()->addHours(2)]);
        $this->actingAs($owner)->post("/trips/{$trip->id}/load", ['crate_id'=>'CR-L1','box_sn'=>$exp->sn])->assertSessionHasErrors('box');
        $this->assertDatabaseMissing('trip_boxes', ['trip_id'=>$trip->id,'box_sn'=>$exp->sn,'removed'=>0]);
        $this->assertSame('stock', $exp->fresh()->status);
    }

    public function test_unload_then_reload_and_depart_creates_transfers_and_stock_moves(): void
    {
        $owner = $this->owner();
        $trip = Trip::create(['no'=>3,'truck'=>'t','status'=>'loading','created_by'=>$owner->id]);
        Crate::create(['id'=>'CR-U1','active'=>true]);
        Crate::create(['id'=>'CR-U2','active'=>true]);
        $this->actingAs($owner)->post("/trips/{$trip->id}/crates", ['crate_id'=>'CR-U1','to_loc'=>'main'])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post("/trips/{$trip->id}/crates", ['crate_id'=>'CR-U2','to_loc'=>'agamy'])->assertSessionHasNoErrors();

        $b1 = $this->factoryBox(5);
        $b2 = $this->factoryBox(6);
        $this->actingAs($owner)->post("/trips/{$trip->id}/load", ['crate_id'=>'CR-U1','box_sn'=>$b1->sn])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post("/trips/{$trip->id}/load", ['crate_id'=>'CR-U2','box_sn'=>$b2->sn])->assertSessionHasNoErrors();

        // unload b1
        $this->actingAs($owner)->post("/trips/{$trip->id}/unload", ['box_sn'=>$b1->sn])->assertSessionHasNoErrors();
        $this->assertSame('stock', $b1->fresh()->status);
        $this->assertNull($b1->fresh()->crate);
        $this->assertSame(1, TripBox::where('trip_id',$trip->id)->where('box_sn',$b1->sn)->where('removed',true)->count());

        // reload b1
        $this->actingAs($owner)->post("/trips/{$trip->id}/load", ['crate_id'=>'CR-U1','box_sn'=>$b1->sn])->assertSessionHasNoErrors();
        $this->assertSame('loaded', $b1->fresh()->status);

        $factoryBefore = (float)StockMove::where('location_id','factory')->sum('qty');
        $this->actingAs($owner)->post("/trips/{$trip->id}/depart")->assertSessionHasNoErrors();
        $trip->refresh();
        $this->assertSame('out', $trip->status);
        $this->assertNotNull($trip->left_at);
        $this->assertSame('transit', $b1->fresh()->status);
        $this->assertSame('transit', $b2->fresh()->status);

        $this->assertDatabaseHas('transfers', ['from_loc'=>'factory','to_loc'=>'main','trip_id'=>$trip->id,'status'=>'transit']);
        $this->assertDatabaseHas('transfers', ['from_loc'=>'factory','to_loc'=>'agamy','trip_id'=>$trip->id,'status'=>'transit']);
        $this->assertDatabaseHas('transfer_boxes', ['box_sn'=>$b1->sn,'state'=>'sent']);
        $this->assertDatabaseHas('transfer_boxes', ['box_sn'=>$b2->sn,'state'=>'sent']);
        $this->assertDatabaseHas('stock_moves', ['box_sn'=>$b1->sn,'location_id'=>'factory','qty'=>-5.0,'kind'=>'transfer']);
        $this->assertDatabaseHas('stock_moves', ['box_sn'=>$b2->sn,'location_id'=>'factory','qty'=>-6.0,'kind'=>'transfer']);

        // no duplicate transfer moves for unloaded-then-reloaded box
        $this->assertSame(1, StockMove::where('box_sn',$b1->sn)->where('kind','transfer')->count());
        $this->assertSame($factoryBefore - 11.0, (float)StockMove::where('location_id','factory')->sum('qty'));

        // cannot depart again
        $this->actingAs($owner)->post("/trips/{$trip->id}/depart")->assertSessionHasErrors('trip');
    }

    public function test_depart_rejects_empty_trip_and_invalid_states(): void
    {
        $owner = $this->owner();
        $trip = Trip::create(['no'=>4,'truck'=>'t','status'=>'loading','created_by'=>$owner->id]);
        Crate::create(['id'=>'CR-E1','active'=>true]);
        $this->actingAs($owner)->post("/trips/{$trip->id}/crates", ['crate_id'=>'CR-E1','to_loc'=>'main'])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post("/trips/{$trip->id}/depart")->assertSessionHasErrors('trip');
        $this->assertSame('loading', $trip->fresh()->status);

        $trip->update(['status'=>'out']);
        $box = $this->factoryBox(2);
        $this->actingAs($owner)->post("/trips/{$trip->id}/load", ['crate_id'=>'CR-E1','box_sn'=>$box->sn])->assertSessionHasErrors('box');
        $this->assertSame('stock', $box->fresh()->status);
    }

    public function test_crate_busy_in_other_trip_and_unauthorized_actions(): void
    {
        $owner = $this->owner();
        $tripA = Trip::create(['no'=>5,'truck'=>'A','status'=>'loading','created_by'=>$owner->id]);
        $tripB = Trip::create(['no'=>6,'truck'=>'B','status'=>'loading','created_by'=>$owner->id]);
        Crate::create(['id'=>'CR-BUSY','active'=>true]);
        $this->actingAs($owner)->post("/trips/{$tripA->id}/crates", ['crate_id'=>'CR-BUSY','to_loc'=>'main'])->assertSessionHasNoErrors();
        $box = $this->factoryBox(4);
        $this->actingAs($owner)->post("/trips/{$tripA->id}/load", ['crate_id'=>'CR-BUSY','box_sn'=>$box->sn])->assertSessionHasNoErrors();

        // crate is busy in another active loading trip
        $this->actingAs($owner)->post("/trips/{$tripB->id}/crates", ['crate_id'=>'CR-BUSY','to_loc'=>'agamy'])->assertSessionHasErrors('crate');

        // unauthorized user cannot operate
        $noPerm = $this->makeUser([]);
        $this->actingAs($noPerm)->post('/trips', ['truck'=>'x'])->assertForbidden();
        $this->actingAs($noPerm)->post("/trips/{$tripA->id}/crates", ['crate_id'=>'CR-BUSY','to_loc'=>'main'])->assertForbidden();
        $this->actingAs($noPerm)->post("/trips/{$tripA->id}/depart")->assertForbidden();
        $this->assertSame('loading', $tripA->fresh()->status);
    }
}
