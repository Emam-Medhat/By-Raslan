<?php

namespace Tests\Feature\Trips;

use App\Models\User;
use App\Modules\Catalog\Models\Item;
use App\Modules\Inventory\Models\Box;
use App\Modules\Inventory\Models\StockMove;
use App\Modules\Organization\Models\Location;
use App\Modules\Trips\Models\Crate;
use App\Modules\Trips\Models\Trip;
use App\Modules\Trips\Models\TripBox;
use App\Modules\Trips\Models\TripCrate;
use App\Modules\Trips\Services\TripService;
use App\Modules\Identity\Models\Permission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TripDepartTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(array $perms = []): User
    {
        $user = User::factory()->create(['is_owner' => false, 'active' => true, 'phone' => '010'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT)]);
        foreach ($perms as $p) {
            Permission::firstOrCreate(['id' => $p], ['grp' => 'test', 'label' => $p]);
            $user->permissions()->attach($p);
        }
        return $user;
    }

    public function test_depart_creates_transfers_moves_stock_and_marks_trip_out(): void
    {
        $factory = Location::firstOrCreate(['id' => 'factory'], ['name' => 'مصنع', 'type' => 'factory', 'active' => true, 'sort' => 1]);
        $branch = Location::firstOrCreate(['id' => 'loc1'], ['name' => 'فرع', 'type' => 'dark', 'active' => true, 'sort' => 2]);
        $item = Item::create(['name' => 'صنف', 'unit' => 'كجم', 'kind' => 'product', 'active' => true, 'sold_by' => 'weight']);
        $crate = Crate::create(['id' => 'C1', 'active' => true]);
        $user = $this->makeUser(['trips.load']);

        $box = Box::create(['item_id' => $item->id, 'location_id' => 'factory', 'weight' => 4, 'remaining' => 4, 'status' => 'stock', 'sn' => 7001]);

        $svc = app(TripService::class);
        $trip = $svc->create('عربية', 'سائق', $user->id);
        $svc->openCrate($trip->id, $crate->id, $branch->id);
        $svc->loadBox($trip->id, $crate->id, $box->sn, $user->id);
        $this->assertSame('loaded', $box->fresh()->status);

        $count = $svc->depart($trip->id, $user->id);
        $this->assertSame(1, $count);

        $trip->refresh();
        $this->assertSame('out', $trip->status);
        $this->assertNotNull($trip->left_at);

        $box->refresh();
        $this->assertSame('transit', $box->status);

        $this->assertDatabaseHas('transfers', [
            'from_loc' => 'factory',
            'to_loc' => 'loc1',
            'status' => 'transit',
            'trip_id' => $trip->id,
        ]);
        $this->assertDatabaseHas('transfer_boxes', [
            'box_sn' => $box->sn,
            'state' => 'sent',
        ]);
        $this->assertDatabaseHas('stock_moves', [
            'box_sn' => $box->sn,
            'item_id' => $item->id,
            'location_id' => 'factory',
            'qty' => -4.0,
            'kind' => 'transfer',
        ]);
    }
}
