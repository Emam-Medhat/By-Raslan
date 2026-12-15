<?php

namespace Tests\Feature\Inventory;

use App\Models\User;
use App\Modules\Catalog\Models\Item;
use App\Modules\Identity\Database\Seeders\IdentitySeeder;
use App\Modules\Identity\Models\Permission;
use App\Modules\Inventory\Models\Box;
use App\Modules\Inventory\Models\StockCount;
use App\Modules\Inventory\Models\StockCountItem;
use App\Modules\Inventory\Models\StockMove;
use App\Modules\Inventory\Services\StockCountService;
use App\Modules\Organization\Database\Seeders\OrganizationSeeder;
use App\Modules\Organization\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryParityTest extends TestCase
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
        $u = User::create(['name' => 'U' . uniqid(), 'phone' => '01' . random_int(100000000, 999999999), 'password' => 'password123', 'active' => true]);
        foreach ($perms as $p) {
            Permission::firstOrCreate(['id' => $p], ['grp' => 't', 'label' => $p]);
            $u->permissions()->attach($p, ['granted_by' => $this->owner()->id]);
        }
        return $u->fresh();
    }

    /** 1. Stock adjustment -> verify stock_moves and resulting balance */
    public function test_adjust_records_move_and_balance(): void
    {
        $item = Item::create(['name' => 'صنف تعديل', 'kind' => 'product', 'unit' => 'كجم', 'active' => true]);

        $this->actingAs($this->owner())->post('/stock/adjust', [
            'item_id' => $item->id, 'location_id' => 'main', 'qty' => '10', 'note' => 'استلام أولي',
        ])->assertRedirect();
        $this->actingAs($this->owner())->post('/stock/adjust', [
            'item_id' => $item->id, 'location_id' => 'main', 'qty' => '-3', 'note' => 'تالف',
        ])->assertRedirect();

        $this->assertDatabaseHas('stock_moves', ['item_id' => $item->id, 'location_id' => 'main', 'kind' => 'adjust', 'qty' => 10, 'reason' => 'استلام أولي']);
        $this->assertDatabaseHas('stock_moves', ['item_id' => $item->id, 'location_id' => 'main', 'kind' => 'adjust', 'qty' => -3, 'reason' => 'تالف']);
        $this->assertSame(7.0, (float) StockMove::where('item_id', $item->id)->where('location_id', 'main')->sum('qty'));
    }

    /** 2. Invalid adjustment -> no database side effects */
    public function test_invalid_adjust_no_side_effects(): void
    {
        $item = Item::create(['name' => 'صنف غير صالح', 'kind' => 'product', 'unit' => 'كجم', 'active' => true]);

        $this->actingAs($this->owner())->post('/stock/adjust', [
            'item_id' => $item->id, 'location_id' => 'main', 'qty' => 'abc', 'note' => 'س',
        ])->assertSessionHasErrors(['qty']);

        $this->assertDatabaseMissing('stock_moves', ['item_id' => $item->id, 'location_id' => 'main', 'kind' => 'adjust']);

        // nonexistent item
        $this->actingAs($this->owner())->post('/stock/adjust', [
            'item_id' => 999999, 'location_id' => 'main', 'qty' => '5',
        ])->assertSessionHasErrors(['item_id']);
        $this->assertDatabaseMissing('stock_moves', ['item_id' => 999999]);
    }

    /** 3. Stock count creation and editing (add item, update item) */
    public function test_stock_count_create_add_edit_item(): void
    {
        $item = Item::create(['name' => 'صنف جرد', 'kind' => 'product', 'unit' => 'قطعة', 'active' => true]);
        StockMove::create(['item_id' => $item->id, 'location_id' => 'roushdy', 'qty' => 10, 'kind' => 'receive']);

        $this->actingAs($this->owner())->post('/stock-counts', [
            'location_id' => 'roushdy', 'notes' => 'جرد تجريبي',
        ])->assertRedirect();
        $count = StockCount::firstOrFail();
        $this->assertSame('draft', $count->status);
        $this->assertSame('roushdy', $count->location_id);

        $this->actingAs($this->owner())->post("/stock-counts/{$count->id}/items", [
            'item_id' => $item->id, 'actual_quantity' => 8,
        ])->assertRedirect();
        $this->assertDatabaseHas('stock_count_items', [
            'stock_count_id' => $count->id, 'item_id' => $item->id, 'system_quantity' => 10,
            'actual_quantity' => 8, 'difference' => -2,
        ]);

        $countItem = StockCountItem::firstOrFail();
        $this->actingAs($this->owner())->put("/stock-count-items/{$countItem->id}", [
            'actual_quantity' => 9,
        ])->assertRedirect();
        $countItem->refresh();
        $this->assertSame(9.0, (float) $countItem->actual_quantity);
        $this->assertSame(-1.0, (float) $countItem->difference);
    }

    /** 4. Stock count approval -> verify exact inventory movements */
    public function test_approve_stock_count_exact_movements(): void
    {
        $item = Item::create(['name' => 'صنف اعتماد', 'kind' => 'product', 'unit' => 'قطعة', 'active' => true]);
        StockMove::create(['item_id' => $item->id, 'location_id' => 'roushdy', 'qty' => 10, 'kind' => 'receive']);

        $count = StockCount::create([
            'location_id' => 'roushdy', 'user_id' => $this->owner()->id, 'count_number' => 'SC-TEST-001', 'status' => 'draft',
        ]);
        StockCountItem::create([
            'stock_count_id' => $count->id, 'item_id' => $item->id, 'system_quantity' => 10,
            'actual_quantity' => 7, 'difference' => -3, 'unit_cost' => 0, 'total_cost' => 0,
        ]);

        $before = (float) StockMove::where('item_id', $item->id)->where('location_id', 'roushdy')->sum('qty');
        $this->assertSame(10.0, $before);

        $this->actingAs($this->owner())->post("/stock-counts/{$count->id}/approve")->assertRedirect();
        $count->refresh();
        $this->assertSame('approved', $count->status);
        $this->assertNotNull($count->approved_at);
        $this->assertNotNull($count->approved_by);

        $this->assertDatabaseHas('stock_moves', [
            'item_id' => $item->id, 'location_id' => 'roushdy', 'qty' => -3, 'kind' => 'adjust',
            'reason' => 'تسوية جرد #SC-TEST-001', 'by' => $this->owner()->id,
        ]);
        $this->assertSame(7.0, (float) StockMove::where('item_id', $item->id)->where('location_id', 'roushdy')->sum('qty'));
    }

    /** 5. Reject invalid/unauthorized stock-count changes */
    public function test_unauthorized_cannot_approve_count(): void
    {
        $item = Item::create(['name' => 'صنف حماية', 'kind' => 'product', 'unit' => 'قطعة', 'active' => true]);
        StockMove::create(['item_id' => $item->id, 'location_id' => 'roushdy', 'qty' => 10, 'kind' => 'receive']);

        $count = StockCount::create([
            'location_id' => 'roushdy', 'user_id' => $this->owner()->id, 'count_number' => 'SC-PROT-001', 'status' => 'draft',
        ]);
        StockCountItem::create([
            'stock_count_id' => $count->id, 'item_id' => $item->id, 'system_quantity' => 10,
            'actual_quantity' => 7, 'difference' => -3,
        ]);

        $clerk = $this->makeUser(['stock.view']);
        $this->actingAs($clerk)->post("/stock-counts/{$count->id}/approve")->assertForbidden();
        $count->refresh();
        $this->assertSame('draft', $count->status);
        $this->assertDatabaseMissing('stock_moves', ['reason' => 'تسوية جرد #SC-PROT-001']);
    }

    public function test_cannot_modify_approved_count(): void
    {
        $item = Item::create(['name' => 'صنف مقفل', 'kind' => 'product', 'unit' => 'قطعة', 'active' => true]);
        $count = StockCount::create([
            'location_id' => 'roushdy', 'user_id' => $this->owner()->id, 'count_number' => 'SC-LOCK-001', 'status' => 'approved',
        ]);
        StockCountItem::create([
            'stock_count_id' => $count->id, 'item_id' => $item->id, 'system_quantity' => 5,
            'actual_quantity' => 5, 'difference' => 0,
        ]);

        // add item to approved count rejected
        $this->actingAs($this->owner())->post("/stock-counts/{$count->id}/items", [
            'item_id' => $item->id, 'actual_quantity' => 3,
        ])->assertSessionHasErrors('count');

        // update item on approved count rejected
        $countItem = StockCountItem::firstOrFail();
        $this->actingAs($this->owner())->put("/stock-count-items/{$countItem->id}", [
            'actual_quantity' => 9,
        ])->assertSessionHasErrors('count');

        $countItem->refresh();
        $this->assertSame(5.0, (float) $countItem->actual_quantity);
    }

    /** 6. Approve the same count twice -> no duplicate movements */
    public function test_double_approve_no_duplicate_moves(): void
    {
        $item = Item::create(['name' => 'صنف مزدوج', 'kind' => 'product', 'unit' => 'قطعة', 'active' => true]);
        StockMove::create(['item_id' => $item->id, 'location_id' => 'roushdy', 'qty' => 10, 'kind' => 'receive']);

        $count = StockCount::create([
            'location_id' => 'roushdy', 'user_id' => $this->owner()->id, 'count_number' => 'SC-DBL-001', 'status' => 'draft',
        ]);
        StockCountItem::create([
            'stock_count_id' => $count->id, 'item_id' => $item->id, 'system_quantity' => 10,
            'actual_quantity' => 6, 'difference' => -4,
        ]);

        $this->actingAs($this->owner())->post("/stock-counts/{$count->id}/approve")->assertRedirect();
        $this->actingAs($this->owner())->post("/stock-counts/{$count->id}/approve")->assertSessionHasErrors('count');

        $moves = StockMove::where('item_id', $item->id)->where('location_id', 'roushdy')
            ->where('kind', 'adjust')->where('reason', 'تسوية جرد #SC-DBL-001')->count();
        $this->assertSame(1, $moves);
        $this->assertSame(6.0, (float) StockMove::where('item_id', $item->id)->where('location_id', 'roushdy')->sum('qty'));
    }

    /** 7. Negative quantities and invalid stock states */
    public function test_adjust_negative_and_nonexistent_state(): void
    {
        $item = Item::create(['name' => 'صنف سالب', 'kind' => 'product', 'unit' => 'كجم', 'active' => true]);

        // negative adjust is allowed (credit) and recorded
        $this->actingAs($this->owner())->post('/stock/adjust', [
            'item_id' => $item->id, 'location_id' => 'main', 'qty' => '-2.5', 'note' => 'خصم', 'override' => '1'
        ])->assertRedirect();
        $this->assertDatabaseHas('stock_moves', ['item_id' => $item->id, 'qty' => -2.5]);
        $this->assertSame(-2.5, (float) StockMove::where('item_id', $item->id)->where('location_id', 'main')->sum('qty'));

        // actual_quantity below zero rejected on count item
        $count = StockCount::create([
            'location_id' => 'main', 'user_id' => $this->owner()->id, 'count_number' => 'SC-NEG-001', 'status' => 'draft',
        ]);
        $this->actingAs($this->owner())->post("/stock-counts/{$count->id}/items", [
            'item_id' => $item->id, 'actual_quantity' => -1,
        ])->assertSessionHasErrors(['actual_quantity']);
    }

    /** 8. Waste disposal -> box state, stock movements, balance */
    public function test_waste_disposal_state_and_balance(): void
    {
        $item = Item::create(['name' => 'صنف هالك', 'kind' => 'product', 'unit' => 'كجم', 'active' => true]);
        StockMove::create(['item_id' => $item->id, 'location_id' => 'main', 'qty' => 5, 'kind' => 'receive']);
        $box = Box::create(['item_id' => $item->id, 'location_id' => 'main', 'weight' => 5, 'status' => 'stock']);

        $user = $this->makeUser(['stock.waste', 'stock.view']);
        $this->actingAs($user)->post('/stock/dispose', [
            'location_id' => 'main', 'kind' => 'waste', 'boxes' => (string) $box->sn, 'reason' => 'تالف',
        ])->assertRedirect();

        $box->refresh();
        $this->assertSame('waste', $box->status);
        $this->assertDatabaseHas('stock_moves', ['box_sn' => $box->sn, 'kind' => 'waste', 'location_id' => 'main', 'qty' => -5]);
        $this->assertSame(0.0, (float) StockMove::where('item_id', $item->id)->where('location_id', 'main')->sum('qty'));
    }

    /** 9. Donation disposal -> source/destination movements and balance conservation */
    public function test_donation_disposal_source_and_destination(): void
    {
        $item = Item::create(['name' => 'صنف تبرع', 'kind' => 'product', 'unit' => 'كجم', 'active' => true]);
        StockMove::create(['item_id' => $item->id, 'location_id' => 'main', 'qty' => 3, 'kind' => 'receive']);
        Location::firstOrCreate(['id' => 'donate'], ['name' => 'تبرعات', 'type' => 'donation', 'active' => true, 'sort' => 99]);
        $box = Box::create(['item_id' => $item->id, 'location_id' => 'main', 'weight' => 3, 'status' => 'stock']);

        $user = $this->makeUser(['stock.donate', 'stock.view']);
        $this->actingAs($user)->post('/stock/dispose', [
            'location_id' => 'main', 'kind' => 'donate', 'boxes' => (string) $box->sn, 'reason' => 'تبرع',
        ])->assertRedirect();

        $box->refresh();
        $this->assertSame('donate', $box->location_id);
        $this->assertDatabaseHas('stock_moves', ['box_sn' => $box->sn, 'kind' => 'donate', 'location_id' => 'main', 'qty' => -3]);
        $this->assertDatabaseHas('stock_moves', ['box_sn' => $box->sn, 'kind' => 'donate', 'location_id' => 'donate', 'qty' => 3]);
        $this->assertSame(0.0, (float) StockMove::where('item_id', $item->id)->where('location_id', 'main')->sum('qty'));
        $this->assertSame(3.0, (float) StockMove::where('item_id', $item->id)->where('location_id', 'donate')->sum('qty'));
    }

    /** 10. Missing-box resolution -> state changes + audit/history records */
    public function test_missing_box_resolution_found_and_lost(): void
    {
        $item = Item::create(['name' => 'صنف ناقصة', 'kind' => 'product', 'unit' => 'كجم', 'active' => true]);

        // set up a transfer where a box is marked missing
        $box = Box::create(['item_id' => $item->id, 'location_id' => 'factory', 'weight' => 4, 'status' => 'stock']);
        $this->actingAs($this->owner())->post('/transfers', [
            'from_loc' => 'factory', 'to_loc' => 'main', 'boxes' => (string) $box->sn,
        ]);
        $transfer = \App\Modules\Transfers\Models\Transfer::firstOrFail();
        \App\Modules\Transfers\Models\TransferBox::where('transfer_id', $transfer->id)->update(['state' => 'missing']);
        $box->update(['status' => 'transit']);
        $box->refresh();
        $this->assertSame('transit', $box->status);

        $admin = $this->makeUser(['stock.adjust', 'stock.view']);
        // resolve as found -> back to stock at destination, history move recorded
        $this->actingAs($admin)->post('/boxes/resolve-missing', [
            'sn' => $box->sn, 'found' => 1, 'note' => 'لقيناها',
        ])->assertRedirect();
        $box->refresh();
        $this->assertSame('stock', $box->status);
        $this->assertSame('main', $box->location_id);
        $this->assertDatabaseHas('stock_moves', [
            'box_sn' => $box->sn, 'kind' => 'transfer', 'location_id' => 'main', 'qty' => 4,
            'ref' => 'T' . $transfer->id,
        ]);
        $this->assertSame(1, StockMove::where('box_sn', $box->sn)->where('ref', 'T' . $transfer->id)->where('location_id', 'main')->count());

        // lost -> status waste
        $box2 = Box::create(['item_id' => $item->id, 'location_id' => 'factory', 'weight' => 2, 'status' => 'stock']);
        $this->actingAs($this->owner())->post('/transfers', [
            'from_loc' => 'factory', 'to_loc' => 'main', 'boxes' => (string) $box2->sn,
        ]);
        $transfer2 = \App\Modules\Transfers\Models\Transfer::orderByDesc('id')->firstOrFail();
        \App\Modules\Transfers\Models\TransferBox::where('transfer_id', $transfer2->id)->update(['state' => 'missing']);
        $box2->update(['status' => 'transit']);
        $this->actingAs($admin)->post('/boxes/resolve-missing', [
            'sn' => $box2->sn, 'found' => 0, 'note' => 'ضاعت',
        ])->assertRedirect();
        $box2->refresh();
        $this->assertSame('waste', $box2->status);
    }

    /** 11. Invalid, duplicate, already-disposed box serial numbers */
    public function test_dispose_invalid_serial_numbers(): void
    {
        // nonexistent serial
        $this->actingAs($this->owner())->post('/stock/dispose', [
            'location_id' => 'main', 'kind' => 'waste', 'boxes' => '999999', 'reason' => 'سبب غير صحيح',
        ])->assertSessionHasErrors('boxes');

        // already-waste box cannot be disposed again
        $item = Item::create(['name' => 'صنف مكرر', 'kind' => 'product', 'unit' => 'كجم', 'active' => true]);
        $box = Box::create(['item_id' => $item->id, 'location_id' => 'main', 'weight' => 2, 'status' => 'waste']);
        $this->actingAs($this->owner())->post('/stock/dispose', [
            'location_id' => 'main', 'kind' => 'waste', 'boxes' => (string) $box->sn, 'reason' => 'سبب',
        ])->assertSessionHasErrors('boxes');
        $box->refresh();
        $this->assertSame('waste', $box->status);
    }

    /** 12. Repeated/double approval -> no duplicate stock effects */
    public function test_repeated_approve_idempotent(): void
    {
        $item = Item::create(['name' => 'صنف تكرار', 'kind' => 'product', 'unit' => 'قطعة', 'active' => true]);
        StockMove::create(['item_id' => $item->id, 'location_id' => 'main', 'qty' => 10, 'kind' => 'receive']);

        $count = StockCount::create([
            'location_id' => 'main', 'user_id' => $this->owner()->id, 'count_number' => 'SC-REP-001', 'status' => 'draft',
        ]);
        StockCountItem::create([
            'stock_count_id' => $count->id, 'item_id' => $item->id, 'system_quantity' => 10,
            'actual_quantity' => 8, 'difference' => -2,
        ]);

        $this->actingAs($this->owner())->post("/stock-counts/{$count->id}/approve")->assertRedirect();
        $this->actingAs($this->owner())->post("/stock-counts/{$count->id}/approve")->assertSessionHasErrors('count');

        $moves = StockMove::where('item_id', $item->id)->where('location_id', 'main')
            ->where('kind', 'adjust')->where('reason', 'تسوية جرد #SC-REP-001')->count();
        $this->assertSame(1, $moves, 'Expected exactly one adjustment move after repeated approval');
        $this->assertSame(8.0, (float) StockMove::where('item_id', $item->id)->where('location_id', 'main')->sum('qty'));
    }

    /** 13. Search, filters, exports, and page permissions */
    public function test_stock_count_index_filters_and_permissions(): void
    {
        StockCount::create(['location_id' => 'roushdy', 'user_id' => $this->owner()->id, 'count_number' => 'SC-F-001', 'status' => 'approved']);
        StockCount::create(['location_id' => 'main', 'user_id' => $this->owner()->id, 'count_number' => 'SC-F-002', 'status' => 'draft']);

        $viewer = $this->makeUser(['stock.view']);
        $this->actingAs($viewer)->get('/stock-counts')->assertOk()->assertSee('جرد المخزون');
        $this->actingAs($viewer)->get('/stock-counts?status=approved')->assertOk()->assertSee('SC-F-001')->assertDontSee('SC-F-002');
        $this->actingAs($viewer)->get('/stock-counts?location=roushdy')->assertOk()->assertSee('SC-F-001');

        // export
        $this->actingAs($this->owner())->get('/stock/export')->assertOk();
        $this->actingAs($this->owner())->get('/stock/export')->assertHeaderContains('content-type', 'text/csv');

        // dispose page permission boundary
        $this->actingAs($viewer)->get('/stock/dispose')->assertOk();
        $this->actingAs($this->makeUser(['stock.view']))->post('/stock/dispose', [
            'location_id' => 'main', 'kind' => 'waste', 'boxes' => '1', 'reason' => 'سبب',
        ])->assertForbidden();
    }

    /** 14. Location and item consistency after every workflow */
    public function test_location_item_consistency_after_workflows(): void
    {
        $item = Item::create(['name' => 'صنف اتساق', 'kind' => 'product', 'unit' => 'كجم', 'active' => true]);
        StockMove::create(['item_id' => $item->id, 'location_id' => 'main', 'qty' => 10, 'kind' => 'receive']);
        $box = Box::create(['item_id' => $item->id, 'location_id' => 'main', 'weight' => 4, 'status' => 'stock']);

        // waste removes the box weight from main balance (10 received - 4 wasted = 6)
        $this->actingAs($this->owner())->post('/stock/dispose', [
            'location_id' => 'main', 'kind' => 'waste', 'boxes' => (string) $box->sn, 'reason' => 'تالف',
        ])->assertRedirect();
        $this->assertSame(6.0, (float) StockMove::where('item_id', $item->id)->where('location_id', 'main')->sum('qty'));

        // re-receive then count verifies location consistency
        StockMove::create(['item_id' => $item->id, 'location_id' => 'roushdy', 'qty' => 6, 'kind' => 'receive']);
        $count = StockCount::create([
            'location_id' => 'roushdy', 'user_id' => $this->owner()->id, 'count_number' => 'SC-C-001', 'status' => 'draft',
        ]);
        $this->actingAs($this->owner())->post("/stock-counts/{$count->id}/items", [
            'item_id' => $item->id, 'actual_quantity' => 6,
        ])->assertRedirect();
        $this->assertSame(6.0, (float) StockCountService::getStockQuantity($item->id, 'roushdy'));
        $this->assertSame(6.0, (float) StockMove::where('item_id', $item->id)->where('location_id', 'main')->sum('qty'));
    }
}
