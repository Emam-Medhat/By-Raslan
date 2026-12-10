<?php

namespace Tests\Feature\Inventory;

use App\Models\User;
use App\Modules\Catalog\Models\Item;
use App\Modules\Identity\Models\Permission;
use App\Modules\Inventory\Models\Box;
use App\Modules\Inventory\Models\StockMove;
use App\Modules\Organization\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StockDisposeTest extends TestCase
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

    private function seedBox(string $loc = 'main', float $weight = 5): array
    {
        Location::firstOrCreate(['id' => $loc], ['name' => $loc, 'type' => 'dark', 'active' => true, 'sort' => 1]);
        Location::firstOrCreate(['id' => 'donate'], ['name' => 'تبرعات', 'type' => 'donation', 'active' => true, 'sort' => 99]);
        $item = Item::create(['name' => 'صنف', 'unit' => 'كجم', 'kind' => 'product', 'active' => true, 'sold_by' => 'weight']);
        // initial stock in
        StockMove::create(['item_id' => $item->id, 'location_id' => $loc, 'qty' => $weight, 'kind' => 'receive', 'by' => null, 'at' => now()]);
        $box = Box::create(['item_id' => $item->id, 'location_id' => $loc, 'weight' => $weight, 'remaining' => $weight, 'status' => 'stock', 'sn' => random_int(1000, 9999)]);
        return [$box, $item, $loc];
    }

    public function test_waste_disposes_box_creates_negative_move_and_marks_waste(): void
    {
        [$box, $item, $loc] = $this->seedBox('main', 5);
        $user = $this->makeUser(['stock.waste']);

        $res = $this->actingAs($user)->post(route('stock.dispose.store'), [
            'location_id' => $loc,
            'kind' => 'waste',
            'boxes' => (string) $box->sn,
            'reason' => 'تالف',
        ]);
        $res->assertRedirect();
        $res->assertSessionHas('status');

        $box->refresh();
        $this->assertSame('waste', $box->status);
        $this->assertDatabaseHas('stock_moves', [
            'box_sn' => $box->sn,
            'kind' => 'waste',
            'location_id' => $loc,
            'qty' => -5.0,
        ]);
        // balance should be back to 0
        $bal = (float) StockMove::where('item_id', $item->id)->where('location_id', $loc)->sum('qty');
        $this->assertSame(0.0, $bal);
    }

    public function test_donate_moves_box_to_donation_location_and_keeps_ledger_balanced(): void
    {
        [$box, $item, $loc] = $this->seedBox('main', 3);
        $user = $this->makeUser(['stock.donate']);

        $res = $this->actingAs($user)->post(route('stock.dispose.store'), [
            'location_id' => $loc,
            'kind' => 'donate',
            'boxes' => (string) $box->sn,
            'reason' => 'تبرع',
        ]);
        $res->assertRedirect();

        $box->refresh();
        $this->assertSame('donate', $box->location_id);
        $this->assertNotSame('waste', $box->status); // donate keeps record, location moved

        $this->assertDatabaseHas('stock_moves', [
            'box_sn' => $box->sn,
            'kind' => 'donate',
            'location_id' => $loc,
            'qty' => -3.0,
        ]);
        $this->assertDatabaseHas('stock_moves', [
            'box_sn' => $box->sn,
            'kind' => 'donate',
            'location_id' => 'donate',
            'qty' => 3.0,
        ]);

        $sourceBal = (float) StockMove::where('item_id', $item->id)->where('location_id', $loc)->sum('qty');
        $donateBal = (float) StockMove::where('item_id', $item->id)->where('location_id', 'donate')->sum('qty');
        $this->assertSame(0.0, $sourceBal);
        $this->assertSame(3.0, $donateBal);
    }

    public function test_dispose_requires_matching_permission(): void
    {
        [$box, $item, $loc] = $this->seedBox('main', 2);
        $user = $this->makeUser([]); // no stock.waste

        $this->actingAs($user)->post(route('stock.dispose.store'), [
            'location_id' => $loc,
            'kind' => 'waste',
            'boxes' => (string) $box->sn,
            'reason' => 'تالف',
        ])->assertForbidden();

        $this->assertSame('stock', $box->fresh()->status);
    }
}
