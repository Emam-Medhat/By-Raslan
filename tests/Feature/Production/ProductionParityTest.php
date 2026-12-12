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

class ProductionParityTest extends TestCase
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

    private function seedStock(string $itemId, string $location, float $qty, ?string $by = null): void
    {
        StockMove::create([
            'item_id' => $itemId, 'location_id' => $location, 'qty' => $qty,
            'kind' => 'receive', 'ref' => 'SEED', 'by' => $by ?? $this->owner()->id,
        ]);
    }

    private function makeProductWithRoute(string $name = 'منتج إنتاج', string $unit = 'كجم', array $sections = ['f-poultry', 'f-wrap']): Item
    {
        $item = Item::create(['name' => $name, 'kind' => 'product', 'unit' => $unit, 'active' => true]);
        $this->actingAs($this->owner())->post("/production/items/{$item->id}/route", ['sections' => $sections])
            ->assertSessionHasNoErrors();
        return $item;
    }

    /** 1. Create production order with valid inputs -> verify persisted records */
    public function test_create_order_valid_persists_order_and_steps(): void
    {
        $item = $this->makeProductWithRoute('منتج صالح', 'كجم', ['f-poultry', 'f-wrap']);
        $qty = 50.5;

        $this->actingAs($this->owner())->post('/production', [
            'item_id' => $item->id, 'qty' => $qty, 'due' => now()->addDays(7)->format('Y-m-d'), 'note' => 'ملاحظة اختبار',
        ])->assertRedirect();

        $order = ProdOrder::with('steps')->firstOrFail();
        $this->assertSame('planned', $order->status);
        $this->assertSame($qty, (float) $order->qty);
        $this->assertSame($item->id, $order->item_id);
        $this->assertSame(now()->addDays(7)->format('Y-m-d'), $order->due->format('Y-m-d'));
        $this->assertSame('ملاحظة اختبار', $order->note);
        $this->assertCount(2, $order->steps);
        $this->assertSame(['f-poultry', 'f-wrap'], $order->steps->sortBy('step')->pluck('section_id')->values()->all());
        $this->assertTrue($order->steps->every(fn ($s) => $s->status === 'waiting'));
        $this->assertNotNull($order->no);
        $this->assertSame($this->owner()->id, $order->created_by);
    }

    /** 2. Reject invalid/incomplete production input without unintended records */
    public function test_create_order_invalid_input_no_records(): void
    {
        $item = $this->makeProductWithRoute();

        // Empty input
        $this->actingAs($this->owner())->post('/production', [])->assertSessionHasErrors(['item_id', 'qty']);
        // Zero qty
        $this->actingAs($this->owner())->post('/production', ['item_id' => $item->id, 'qty' => 0])->assertSessionHasErrors(['qty']);
        // Negative qty
        $this->actingAs($this->owner())->post('/production', ['item_id' => $item->id, 'qty' => -10])->assertSessionHasErrors(['qty']);
        // Nonexistent item
        $this->actingAs($this->owner())->post('/production', ['item_id' => 999999, 'qty' => 10])->assertSessionHasErrors(['item_id']);
        // Item without route
        $noRouteItem = Item::create(['name' => 'بدون مسار', 'kind' => 'product', 'unit' => 'كجم', 'active' => true]);
        $this->actingAs($this->owner())->post('/production', ['item_id' => $noRouteItem->id, 'qty' => 10])->assertSessionHasErrors('order');

        $this->assertSame(0, ProdOrder::count());
    }

    /** 3. Insufficient material stock prevents production from proceeding */
    public function test_insufficient_stock_blocks_start_step(): void
    {
        $item = $this->makeProductWithRoute('منتج مخزون', 'كجم', ['f-poultry']);
        $this->actingAs($this->owner())->post('/production', ['item_id' => $item->id, 'qty' => 100]);
        $order = ProdOrder::firstOrFail();

        // No stock at f-poultry -> start should fail
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/start", ['in_weight' => 50])
            ->assertSessionHasErrors('step');

        $step = ProdStep::where('order_id', $order->id)->where('step', 1)->firstOrFail();
        $this->assertSame('waiting', $step->status);
        $this->assertNull($step->in_weight);

        // Order status unchanged
        $this->assertSame('planned', $order->fresh()->status);
    }

    /** 4. Execute production -> verify exact material consumption and stock movements */
    public function test_execute_production_consumption_and_output_moves(): void
    {
        $item = $this->makeProductWithRoute('منتج تنفيذ', 'كجم', ['f-poultry', 'f-wrap']);
        $this->seedStock($item->id, 'f-poultry', 100);

        $this->actingAs($this->owner())->post('/production', ['item_id' => $item->id, 'qty' => 100]);
        $order = ProdOrder::firstOrFail();

        $movesBefore = StockMove::count();

        // Start step 1: consume 100 kg at f-poultry
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/start", ['in_weight' => 100])->assertSessionHasNoErrors();

        // Consumption move recorded
        $this->assertDatabaseHas('stock_moves', [
            'item_id' => $item->id, 'location_id' => 'f-poultry', 'qty' => -100,
            'kind' => 'production', 'ref' => 'P' . $order->id . '-S1',
        ]);

        // Balance at f-poultry is now 0
        $this->assertSame(0.0, (float) StockMove::where('item_id', $item->id)->where('location_id', 'f-poultry')->sum('qty'));

        // Finish step 1: output 95 kg, waste 5 kg at f-poultry
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/finish", ['out_weight' => 95, 'waste' => 5])->assertSessionHasNoErrors();

        // Output move recorded
        $this->assertDatabaseHas('stock_moves', [
            'item_id' => $item->id, 'location_id' => 'f-poultry', 'qty' => 95,
            'kind' => 'production', 'ref' => 'P' . $order->id . '-S1',
        ]);

        // Balance at f-poultry: seed 100 - 100 + 95 = 95
        $this->assertSame(95.0, (float) StockMove::where('item_id', $item->id)->where('location_id', 'f-poultry')->sum('qty'));

        $this->assertSame($movesBefore + 2, StockMove::count());
    }

    /** 5. Finished-goods output recorded correctly and inventory balances updated */
    public function test_finished_goods_output_and_inventory_balance(): void
    {
        $item = $this->makeProductWithRoute('منتج نهائى', 'كرتونة', ['f-poultry', 'f-wrap']);
        $this->seedStock($item->id, 'f-poultry', 200);

        $this->actingAs($this->owner())->post('/production', ['item_id' => $item->id, 'qty' => 100]);
        $order = ProdOrder::firstOrFail();

        // Complete all steps
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/start", ['in_weight' => 100])->assertSessionHasNoErrors();
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/finish", ['out_weight' => 98, 'waste' => 2])->assertSessionHasNoErrors();

        // Step 2: seed stock at f-wrap (input comes from step 1 output at f-poultry, but for simplicity seed at f-wrap)
        $this->seedStock($item->id, 'f-wrap', 98);

        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/2/start", ['in_weight' => 98])->assertSessionHasNoErrors();
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/2/finish", ['out_weight' => 95, 'waste' => 3])->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertSame('done', $order->status);

        // Final balance at f-wrap: seed 98 - consume 98 + produce 95 = 95
        $this->assertSame(95.0, (float) StockMove::where('item_id', $item->id)->where('location_id', 'f-wrap')->sum('qty'));
    }

    /** 6. Partial production and completion behavior */
    public function test_partial_production_status_transitions(): void
    {
        $item = $this->makeProductWithRoute('منتج جزئي', 'كجم', ['f-poultry', 'f-wrap']);
        $this->seedStock($item->id, 'f-poultry', 100);

        $this->actingAs($this->owner())->post('/production', ['item_id' => $item->id, 'qty' => 100]);
        $order = ProdOrder::firstOrFail();
        $this->assertSame('planned', $order->status);

        // Start step 1 -> order becomes running
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/start", ['in_weight' => 100])->assertSessionHasNoErrors();
        $this->assertSame('running', $order->fresh()->status);

        // Finish step 1 -> still running (step 2 pending)
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/finish", ['out_weight' => 90, 'waste' => 10])->assertSessionHasNoErrors();
        $this->assertSame('running', $order->fresh()->status);

        // Seed stock for step 2 and finish it -> order becomes done
        $this->seedStock($item->id, 'f-wrap', 90);
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/2/start", ['in_weight' => 90])->assertSessionHasNoErrors();
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/2/finish", ['out_weight' => 85, 'waste' => 5])->assertSessionHasNoErrors();

        $this->assertSame('done', $order->fresh()->status);
    }

    /** 7. Waste/rejected quantities and their effects */
    public function test_waste_quantities_effects(): void
    {
        $item = $this->makeProductWithRoute('منتج هالك', 'كجم', ['f-poultry']);
        $this->seedStock($item->id, 'f-poultry', 100);

        $this->actingAs($this->owner())->post('/production', ['item_id' => $item->id, 'qty' => 100]);
        $order = ProdOrder::firstOrFail();

        // Finish with high waste: out=70, waste=30 (total 100 = in_weight, within 5% tolerance)
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/start", ['in_weight' => 100])->assertSessionHasNoErrors();
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/finish", ['out_weight' => 70, 'waste' => 30])->assertSessionHasNoErrors();

        $step = ProdStep::where('order_id', $order->id)->where('step', 1)->firstOrFail();
        $this->assertSame(70.0, (float) $step->out_weight);
        $this->assertSame(30.0, (float) $step->waste);

        // Stock balance: seed 100 - 100 + 70 = 70 (waste 30 lost)
        $this->assertSame(70.0, (float) StockMove::where('item_id', $item->id)->where('location_id', 'f-poultry')->sum('qty'));
    }

    /** 8. Invalid quantities: zero, negative, exceeding limits */
    public function test_invalid_quantities_rejected(): void
    {
        $item = $this->makeProductWithRoute('منتج كميات', 'كجم', ['f-poultry']);
        $this->seedStock($item->id, 'f-poultry', 100);

        $this->actingAs($this->owner())->post('/production', ['item_id' => $item->id, 'qty' => 100]);
        $order = ProdOrder::firstOrFail();

        // Zero in_weight
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/start", ['in_weight' => 0])->assertSessionHasErrors(['in_weight']);
        // Negative in_weight
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/start", ['in_weight' => -5])->assertSessionHasErrors(['in_weight']);

        // Valid start
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/start", ['in_weight' => 100])->assertSessionHasNoErrors();

        // Zero out_weight
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/finish", ['out_weight' => 0, 'waste' => 0])->assertSessionHasErrors(['out_weight']);
        // Negative out_weight
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/finish", ['out_weight' => -1, 'waste' => 0])->assertSessionHasErrors(['out_weight']);
        // Out + waste > in_weight * 1.05 (105)
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/finish", ['out_weight' => 60, 'waste' => 50])->assertSessionHasErrors('step');

        // Valid finish
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/finish", ['out_weight' => 90, 'waste' => 10])->assertSessionHasNoErrors();
    }

    /** 9. Cancellation behavior -> stock not corrupted or double-adjusted */
    public function test_cancel_order_stock_not_corrupted(): void
    {
        $item = $this->makeProductWithRoute('منتج إلغاء', 'كجم', ['f-poultry', 'f-wrap']);
        $this->seedStock($item->id, 'f-poultry', 100);

        $this->actingAs($this->owner())->post('/production', ['item_id' => $item->id, 'qty' => 100]);
        $order = ProdOrder::firstOrFail();

        // Start step 1 (consumes stock)
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/start", ['in_weight' => 100])->assertSessionHasNoErrors();
        // seed 100 + consume -100 = 0
        $this->assertSame(0.0, (float) StockMove::where('item_id', $item->id)->where('location_id', 'f-poultry')->sum('qty'));

        // Cancel the order
        $this->actingAs($this->owner())->post("/production/{$order->id}/cancel")->assertRedirect();
        $order->refresh();
        $this->assertSame('cancelled', $order->status);

        // Cannot cancel again
        $this->actingAs($this->owner())->post("/production/{$order->id}/cancel")->assertSessionHasErrors('order');
        $order->refresh();
        $this->assertSame('cancelled', $order->status);

        // Stock not double-adjusted: seed 100 - 100 = 0, still just one consumption move
        $this->assertSame(0.0, (float) StockMove::where('item_id', $item->id)->where('location_id', 'f-poultry')->sum('qty'));
        $consumptionMoves = StockMove::where('item_id', $item->id)->where('location_id', 'f-poultry')
            ->where('kind', 'production')->where('qty', -100)->count();
        $this->assertSame(1, $consumptionMoves);

        // Cannot pack a cancelled order
        $this->actingAs($this->owner())->post('/pack', ['code' => $item->id . '|10', 'order_id' => $order->id, 'location_id' => 'factory'])
            ->assertSessionHasErrors('pack');
    }

    /** 10. Repeated submissions/transitions -> no duplicates */
    public function test_repeated_approve_no_duplicates(): void
    {
        $item = $this->makeProductWithRoute('منتج تكرار', 'كجم', ['f-poultry']);
        $this->seedStock($item->id, 'f-poultry', 100);

        $this->actingAs($this->owner())->post('/production', ['item_id' => $item->id, 'qty' => 100]);
        $order = ProdOrder::firstOrFail();

        // Start step 1 once
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/start", ['in_weight' => 100])->assertSessionHasNoErrors();

        // Repeat start -> rejected (already running)
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/start", ['in_weight' => 100])->assertSessionHasErrors('step');

        // Only one consumption move
        $consumptionMoves = StockMove::where('item_id', $item->id)->where('location_id', 'f-poultry')
            ->where('kind', 'production')->where('qty', -100)->count();
        $this->assertSame(1, $consumptionMoves);

        // Finish step 1
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/finish", ['out_weight' => 90, 'waste' => 10])->assertSessionHasNoErrors();

        // Repeat finish -> rejected (already done)
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/finish", ['out_weight' => 90, 'waste' => 10])->assertSessionHasErrors('step');

        // Only one output move
        $outputMoves = StockMove::where('item_id', $item->id)->where('location_id', 'f-poultry')
            ->where('kind', 'production')->where('qty', 90)->count();
        $this->assertSame(1, $outputMoves);
    }

    /** 11. Unauthorized users cannot access production operations */
    public function test_unauthorized_production_access(): void
    {
        $item = $this->makeProductWithRoute('منتج حماية', 'كجم', ['f-poultry']);
        $this->seedStock($item->id, 'f-poultry', 100);

        $clerk = $this->makeUser(['stock.view']);
        $owner = $this->owner();

        $this->actingAs($owner)->post('/production', ['item_id' => $item->id, 'qty' => 100]);
        $order = ProdOrder::firstOrFail();

        // Unauthorized cannot create order
        $this->actingAs($clerk)->post('/production', ['item_id' => $item->id, 'qty' => 100])->assertForbidden();
        // Unauthorized cannot set route
        $this->actingAs($clerk)->post("/production/items/{$item->id}/route", ['sections' => ['f-poultry']])->assertForbidden();
        // Unauthorized cannot start step
        $this->actingAs($clerk)->post("/production/{$order->id}/steps/1/start", ['in_weight' => 100])->assertForbidden();
        // Unauthorized cannot finish step
        $this->actingAs($clerk)->post("/production/{$order->id}/steps/1/finish", ['out_weight' => 90, 'waste' => 10])->assertForbidden();
        // Unauthorized cannot cancel
        $this->actingAs($clerk)->post("/production/{$order->id}/cancel")->assertForbidden();
        // Unauthorized cannot pack
        $this->actingAs($clerk)->post('/pack', ['code' => $item->id . '|10', 'order_id' => $order->id, 'location_id' => 'factory'])->assertForbidden();
        // Unauthorized cannot pack finish
        $this->actingAs($clerk)->post('/pack/finish', ['order_id' => $order->id])->assertForbidden();
        // Unauthorized cannot access station
        $this->actingAs($clerk)->get('/production/station')->assertForbidden();
        // Unauthorized cannot access routes page
        $this->actingAs($clerk)->get('/production/routes')->assertForbidden();
        // Unauthorized cannot view production index (needs stock.view which clerk has)
        $this->actingAs($clerk)->get('/production')->assertOk();
        // But a user with no perms cannot
        $this->actingAs($this->makeUser([]))->get('/production')->assertForbidden();
    }

    /** 12. Invalid state transitions rejected */
    public function test_invalid_state_transitions_rejected(): void
    {
        $item = $this->makeProductWithRoute('منتج حالات', 'كجم', ['f-poultry']);
        $this->seedStock($item->id, 'f-poultry', 100);

        $this->actingAs($this->owner())->post('/production', ['item_id' => $item->id, 'qty' => 100]);
        $order = ProdOrder::firstOrFail();

        // Cannot finish a waiting step (not started yet)
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/finish", ['out_weight' => 90, 'waste' => 10])
            ->assertSessionHasErrors('step');

        // Cannot start step 2 before step 1 done
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/2/start", ['in_weight' => 100])
            ->assertSessionHasErrors('step');

        // Start step 1
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/start", ['in_weight' => 100])->assertSessionHasNoErrors();

        // Cannot start again (already running)
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/start", ['in_weight' => 100])
            ->assertSessionHasErrors('step');

        // Finish step 1
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/finish", ['out_weight' => 90, 'waste' => 10])->assertSessionHasNoErrors();

        // Cannot finish again (already done)
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/finish", ['out_weight' => 90, 'waste' => 10])
            ->assertSessionHasErrors('step');

        // Cancel a done order -> rejected
        $this->actingAs($this->owner())->post("/production/{$order->id}/cancel")->assertSessionHasErrors('order');
    }

    /** 13. Internal consistency: records, consumption, output, waste, stock movements */
    public function test_internal_consistency_full_workflow(): void
    {
        $item = $this->makeProductWithRoute('منتج اتساق', 'كجم', ['f-poultry', 'f-wrap']);
        $this->seedStock($item->id, 'f-poultry', 200);

        $this->actingAs($this->owner())->post('/production', ['item_id' => $item->id, 'qty' => 100, 'note' => 'اختبار اتساق']);
        $order = ProdOrder::with('steps')->firstOrFail();

        // Complete step 1
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/start", ['in_weight' => 100])->assertSessionHasNoErrors();
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/finish", ['out_weight' => 95, 'waste' => 5])->assertSessionHasNoErrors();

        // Complete step 2
        $this->seedStock($item->id, 'f-wrap', 95);
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/2/start", ['in_weight' => 95])->assertSessionHasNoErrors();
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/2/finish", ['out_weight' => 92, 'waste' => 3])->assertSessionHasNoErrors();

        $order->refresh();

        // Order status
        $this->assertSame('done', $order->status);

        // Steps consistency
        $step1 = $order->steps->where('step', 1)->first();
        $step2 = $order->steps->where('step', 2)->first();
        $this->assertSame('done', $step1->status);
        $this->assertSame('done', $step2->status);
        $this->assertSame(100.0, (float) $step1->in_weight);
        $this->assertSame(95.0, (float) $step1->out_weight);
        $this->assertSame(5.0, (float) $step1->waste);
        $this->assertSame(95.0, (float) $step2->in_weight);
        $this->assertSame(92.0, (float) $step2->out_weight);
        $this->assertSame(3.0, (float) $step2->waste);

        // Stock movements: step1 consume 100, step1 produce 95, step2 consume 95, step2 produce 92
        $totalMoves = StockMove::where('item_id', $item->id)->where('kind', 'production')->count();
        $this->assertSame(4, $totalMoves);

        // Balance at f-poultry: seed 200 - 100 + 95 = 195
        $this->assertSame(195.0, (float) StockMove::where('item_id', $item->id)->where('location_id', 'f-poultry')->sum('qty'));
        // Balance at f-wrap: seed 95 - 95 + 92 = 92
        $this->assertSame(92.0, (float) StockMove::where('item_id', $item->id)->where('location_id', 'f-wrap')->sum('qty'));

        // All moves have correct refs
        $this->assertDatabaseHas('stock_moves', ['ref' => 'P' . $order->id . '-S1', 'qty' => -100]);
        $this->assertDatabaseHas('stock_moves', ['ref' => 'P' . $order->id . '-S1', 'qty' => 95]);
        $this->assertDatabaseHas('stock_moves', ['ref' => 'P' . $order->id . '-S2', 'qty' => -95]);
        $this->assertDatabaseHas('stock_moves', ['ref' => 'P' . $order->id . '-S2', 'qty' => 92]);
    }

    /** Pack integration: pack after production, then pack finish */
    public function test_pack_after_production_updates_order_and_boxes(): void
    {
        $item = $this->makeProductWithRoute('منتج تغليف', 'كرتونة', ['f-poultry', 'f-wrap']);
        $this->seedStock($item->id, 'f-poultry', 100);

        $this->actingAs($this->owner())->post('/production', ['item_id' => $item->id, 'qty' => 100]);
        $order = ProdOrder::firstOrFail();

        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/start", ['in_weight' => 100])->assertSessionHasNoErrors();
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/finish", ['out_weight' => 100, 'waste' => 0])->assertSessionHasNoErrors();

        // Pack boxes against the order
        $this->actingAs($this->owner())->post('/pack', ['code' => $item->id . '|10', 'order_id' => $order->id, 'location_id' => 'factory'])->assertSessionHasNoErrors();
        $this->actingAs($this->owner())->post('/pack', ['code' => $item->id . '|10', 'order_id' => $order->id, 'location_id' => 'factory'])->assertSessionHasNoErrors();

        $this->assertSame(2, Box::where('prod_order_id', $order->id)->count());
        $this->assertSame(20.0, (float) Box::where('prod_order_id', $order->id)->sum('weight'));

        // Pack finish closes the order
        $this->actingAs($this->owner())->post('/pack/finish', ['order_id' => $order->id])->assertSessionHasNoErrors();
        $order->refresh();
        $this->assertSame('done', $order->status);
    }

    /** Pack rejects after order is done */
    public function test_pack_rejects_after_order_done(): void
    {
        $item = $this->makeProductWithRoute('منتج مكتمل', 'كرتونة', ['f-poultry']);
        $this->seedStock($item->id, 'f-poultry', 100);

        $this->actingAs($this->owner())->post('/production', ['item_id' => $item->id, 'qty' => 100]);
        $order = ProdOrder::firstOrFail();

        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/start", ['in_weight' => 100])->assertSessionHasNoErrors();
        $this->actingAs($this->owner())->post("/production/{$order->id}/steps/1/finish", ['out_weight' => 100, 'waste' => 0])->assertSessionHasNoErrors();

        // Order is now done (only one step)
        $this->assertSame('done', $order->fresh()->status);

        // Cannot pack after done
        $this->actingAs($this->owner())->post('/pack', ['code' => $item->id . '|10', 'order_id' => $order->id, 'location_id' => 'factory'])
            ->assertSessionHasErrors('pack');
    }
}
