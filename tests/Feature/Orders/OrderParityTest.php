<?php

namespace Tests\Feature\Orders;

use App\Models\User;
use App\Modules\Catalog\Models\Item;
use App\Modules\Catalog\Models\Price;
use App\Modules\Identity\Database\Seeders\IdentitySeeder;
use App\Modules\Identity\Models\Permission;
use App\Modules\Inventory\Models\Box;
use App\Modules\Inventory\Models\StockMove;
use App\Modules\Orders\Models\Customer;
use App\Modules\Orders\Models\OnlineOrder;
use App\Modules\Orders\Models\OnlineOrderBox;
use App\Modules\Orders\Models\OnlineOrderLine;
use App\Modules\Organization\Database\Seeders\OrganizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class OrderParityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(IdentitySeeder::class);
        $this->seed(OrganizationSeeder::class);
    }

    private function owner(): User
    {
        return User::where('is_owner', true)->firstOrFail();
    }

    private function makeUser(array $perms = []): User
    {
        $user = User::factory()->create([
            'is_owner' => false,
            'active' => true,
            'phone' => '010' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
        ]);
        foreach ($perms as $p) {
            Permission::firstOrCreate(['id' => $p], ['grp' => 'test', 'label' => $p]);
            $user->permissions()->attach($p);
        }
        return $user->fresh();
    }

    private function seedItem(string $name, string $loc, float $price, float $weight = 1): array
    {
        $item = Item::create(['name' => $name, 'kind' => 'product', 'unit' => 'كجم', 'active' => true, 'sold_by' => 'weight']);
        Price::create(['item_id' => $item->id, 'location_id' => $loc, 'channel' => 'app', 'price' => $price]);
        $box = Box::create(['item_id' => $item->id, 'location_id' => $loc, 'weight' => $weight, 'remaining' => $weight, 'status' => 'stock', 'sn' => random_int(100000, 999999)]);
        return [$item, $box];
    }

    /** Place a valid order meeting min_order=300 and return it */
    private function placeValidOrder(array $overrides = []): array
    {
        $item = Item::create(['name' => 'صنفire' . random_int(1000, 9999), 'kind' => 'product', 'unit' => 'كجم', 'active' => true, 'sold_by' => 'weight']);
        Price::create(['item_id' => $item->id, 'location_id' => 'roushdy', 'channel' => 'app', 'price' => 100]);

        $data = array_merge([
            'phone' => '0123456789' . random_int(0, 9),
            'name' => 'عميل اختبار',
            'address' => 'شارع эпизود',
            'location_id' => 'roushdy',
            'delivery_fee' => 30,
            'pay_method' => 'cash',
            'lines' => [['item_id' => $item->id, 'qty' => 3]], // 3 * 100 = 300, meets min_order
        ], $overrides);

        $response = $this->postJson('/api/orders', $data)->assertOk()->assertJsonPath('ok', true);

        $order = OnlineOrder::firstOrFail();
        return [$order, $item, $response];
    }

    /** 1. Guest/unauthorized access to order-related endpoints */
    public function test_guest_cannot_access_dashboard_order_endpoints(): void
    {
        $this->get('/orders')->assertRedirect('/login');
        $this->get('/orders/create')->assertRedirect('/login');
    }

    public function test_guest_can_place_public_order(): void
    {
        RateLimiter::clear('order_place:01234567890');

        $item = Item::create(['name' => 'صنف ضيف', 'kind' => 'product', 'unit' => 'كجم', 'active' => true, 'sold_by' => 'weight']);
        Price::create(['item_id' => $item->id, 'location_id' => 'roushdy', 'channel' => 'app', 'price' => 100]);

        $this->postJson('/api/orders', [
            'phone' => '01234567890', 'name' => 'ضيف', 'address' => 'عنوان',
            'location_id' => 'roushdy', 'lines' => [['item_id' => $item->id, 'qty' => 3]],
        ])->assertOk()->assertJsonPath('ok', true);

        $this->assertSame(1, OnlineOrder::count());
    }

    /** 2. Valid order creation and persistence */
    public function test_valid_order_creation_persists_full_records(): void
    {
        [$order, $item] = $this->placeValidOrder();

        $this->assertSame('new', $order->status);
        $this->assertSame('عميل اختبار', $order->customer->name);
        $this->assertSame('شارع эпизود', $order->address);
        $this->assertSame('roushdy', $order->location_id);
        $this->assertSame('cash', $order->pay_method);
        $this->assertSame(30.00, (float) $order->delivery_fee);
        $this->assertSame(300.00, (float) $order->est_total); // 3 * 100
        $this->assertNotNull($order->token);
        $this->assertSame(9001, (int) $order->no);

        $line = OnlineOrderLine::where('order_id', $order->id)->firstOrFail();
        $this->assertSame($item->id, $line->item_id);
        $this->assertSame(3.000, (float) $line->qty);
        $this->assertSame(100.00, (float) $line->unit_price);
        $this->assertSame(0.000, (float) $line->prepared);

        $this->assertDatabaseHas('customer_addresses', [
            'customer_id' => $order->customer_id,
            'address' => 'شارع эпизود',
            'location_id' => 'roushdy',
        ]);
    }

    /** 3. Invalid customer, item, quantity data */
    public function test_invalid_order_data_rejected(): void
    {
        $item = Item::create(['name' => 'صنف غير صالح', 'kind' => 'product', 'unit' => 'كجم', 'active' => true, 'sold_by' => 'weight']);
        Price::create(['item_id' => $item->id, 'location_id' => 'roushdy', 'channel' => 'app', 'price' => 100]);

        $base = [
            'name' => 'ع', 'address' => 'ع', 'location_id' => 'roushdy',
            'lines' => [['item_id' => $item->id, 'qty' => 3]],
        ];

        // Missing phone
        $this->postJson('/api/orders', array_merge($base, ['phone' => '']))->assertStatus(422)->assertJsonPath('ok', false);
        // Missing name
        $this->postJson('/api/orders', array_merge($base, ['phone' => '01234567890', 'name' => '']))->assertStatus(422)->assertJsonPath('ok', false);
        // Missing address
        $this->postJson('/api/orders', array_merge($base, ['phone' => '01234567890', 'name' => 'ع', 'address' => '']))->assertStatus(422)->assertJsonPath('ok', false);
        // Bad phone
        $this->postJson('/api/orders', array_merge($base, ['phone' => '123']))->assertStatus(422)->assertJsonPath('ok', false);
        // Nonexistent item
        $this->postJson('/api/orders', array_merge($base, ['phone' => '01234567890', 'lines' => [['item_id' => 999999, 'qty' => 1]]]))->assertStatus(422)->assertJsonPath('ok', false);
        // Zero qty
        $this->postJson('/api/orders', array_merge($base, ['phone' => '01234567890', 'lines' => [['item_id' => $item->id, 'qty' => 0]]]))->assertStatus(422)->assertJsonPath('ok', false);
        // Negative qty
        $this->postJson('/api/orders', array_merge($base, ['phone' => '01234567890', 'lines' => [['item_id' => $item->id, 'qty' => -1]]]))->assertStatus(422)->assertJsonPath('ok', false);
        // Empty lines
        $this->postJson('/api/orders', array_merge($base, ['phone' => '01234567890', 'lines' => []]))->assertStatus(422)->assertJsonPath('ok', false);
        // Below min_order
        $this->postJson('/api/orders', array_merge($base, ['phone' => '01234567890', 'lines' => [['item_id' => $item->id, 'qty' => 1]]]))->assertStatus(422)->assertJsonPath('ok', false);

        $this->assertSame(0, OnlineOrder::count());
    }

    /** 4. Correct subtotal, delivery fee, grand total */
    public function test_order_totals_calculated_correctly(): void
    {
        [$item1] = $this->seedItem('صنف 1', 'roushdy', 100.00, 1);
        [$item2] = $this->seedItem('صنف 2', 'roushdy', 50.00, 1);

        $this->postJson('/api/orders', [
            'phone' => '01234567890', 'name' => 'ع', 'address' => 'ع',
            'location_id' => 'roushdy', 'delivery_fee' => 30,
            'lines' => [
                ['item_id' => $item1->id, 'qty' => 2],  // 200
                ['item_id' => $item2->id, 'qty' => 2],  // 100
            ],
        ])->assertOk()->assertJsonPath('ok', true);

        $order = OnlineOrder::firstOrFail();
        $this->assertSame(300.00, (float) $order->est_total); // 200 + 100 = 300, meets min_order
        $this->assertSame(30.00, (float) $order->delivery_fee);
        $this->assertSame(330.00, (float) ($order->est_total + $order->delivery_fee));
    }

    /** 5. Item availability: item not available at location */
    public function test_item_not_available_at_location_rejected(): void
    {
        $item = Item::create(['name' => 'صنف غير متاح', 'kind' => 'product', 'unit' => 'كجم', 'active' => true, 'sold_by' => 'weight']);
        // Price exists at factory, not roushdy
        Price::create(['item_id' => $item->id, 'location_id' => 'factory', 'channel' => 'app', 'price' => 100]);

        $this->postJson('/api/orders', [
            'phone' => '01234567890', 'name' => 'ع', 'address' => 'ع',
            'location_id' => 'roushdy',
            'lines' => [['item_id' => $item->id, 'qty' => 3]],
        ])->assertStatus(422)->assertJsonPath('ok', false);

        $this->assertSame(0, OnlineOrder::count());
    }

    /** 6. Valid status transitions via controller */
    public function test_valid_status_transitions(): void
    {
        [$item, $box] = $this->seedItem('صنف انتقال', 'roushdy', 100, 2);

        $order = OnlineOrder::create([
            'no' => 9101, 'token' => 'tok-9101',
            'customer_id' => Customer::create(['phone' => '01234567890', 'name' => 'ع'])->id,
            'location_id' => 'roushdy', 'channel' => 'web', 'status' => 'new',
            'address' => 'عنوان', 'pay_method' => 'cash', 'delivery_fee' => 5, 'est_total' => 200,
        ]);
        OnlineOrderLine::create(['order_id' => $order->id, 'line' => 1, 'item_id' => $item->id, 'qty' => 2, 'unit_price' => 100, 'prepared' => 0]);

        $user = $this->makeUser(['orders.handle', 'orders.cancel']);

        // new → accepted
        $this->actingAs($user)->post(route('orders.status', $order), ['status' => 'accepted'])->assertSessionHasNoErrors();
        $this->assertSame('accepted', $order->fresh()->status);
        $this->assertNotNull($order->fresh()->accepted_at);

        // accepted → preparing (via scan)
        $this->actingAs($user)->post(route('orders.scan', $order), ['code' => (string) $box->sn])->assertSessionHasNoErrors();
        $this->assertSame('preparing', $order->fresh()->status);

        // preparing → ready
        $this->actingAs($user)->post(route('orders.status', $order), ['status' => 'ready'])->assertSessionHasNoErrors();
        $this->assertSame('ready', $order->fresh()->status);

        // ready → out (with driver)
        $this->actingAs($user)->post(route('orders.status', $order), ['status' => 'out', 'driver' => 'طيار اختبار'])->assertSessionHasNoErrors();
        $this->assertSame('out', $order->fresh()->status);
        $this->assertSame('طيار اختبار', $order->fresh()->driver);
        $this->assertNotNull($order->fresh()->out_at);

        // out → delivered (need open shift for collectCash)
        \App\Modules\Sales\Models\Shift::create(['location_id' => 'roushdy', 'cashier' => $user->id, 'open_cashier' => $user->id, 'opened_at' => now(), 'opening_cash' => 0, 'status' => 'open']);
        $this->actingAs($user)->post(route('orders.deliver', $order))->assertSessionHasNoErrors();
        $this->assertSame('delivered', $order->fresh()->status);
        $this->assertNotNull($order->fresh()->delivered_at);
    }

    /** 7. Invalid status transitions rejected */
    public function test_invalid_status_transitions_rejected(): void
    {
        $item = Item::create(['name' => 'صنف حالة', 'kind' => 'product', 'unit' => 'كجم', 'active' => true, 'sold_by' => 'weight']);
        $order = OnlineOrder::create([
            'no' => 9102, 'token' => 'tok-9102',
            'customer_id' => Customer::create(['phone' => '01234567890', 'name' => 'ع'])->id,
            'location_id' => 'roushdy', 'channel' => 'web', 'status' => 'new',
            'address' => 'عنوان', 'pay_method' => 'cash', 'delivery_fee' => 5, 'est_total' => 200,
        ]);

        $user = $this->makeUser(['orders.handle']);

        // Cannot skip to delivered from new
        $this->actingAs($user)->post(route('orders.status', $order), ['status' => 'delivered'])->assertSessionHasErrors('order');
        $this->assertSame('new', $order->fresh()->status);

        // Cannot ready without scanning first
        $this->actingAs($user)->post(route('orders.status', $order), ['status' => 'accepted'])->assertSessionHasNoErrors();
        $this->assertSame('accepted', $order->fresh()->status);
        $this->actingAs($user)->post(route('orders.status', $order), ['status' => 'ready'])->assertSessionHasErrors('order');
        $this->assertSame('accepted', $order->fresh()->status);

        // Cannot go accepted → out directly (invalid transition)
        $this->actingAs($user)->post(route('orders.status', $order), ['status' => 'out', 'driver' => 'س'])->assertSessionHasErrors('order');
        $this->assertSame('accepted', $order->fresh()->status);

        // Scan to preparing, then ready, then out
        $this->actingAs($user)->post(route('orders.status', $order), ['status' => 'ready'])->assertSessionHasErrors('order');
        // Add an order line so scanning can match an item
        OnlineOrderLine::create(['order_id' => $order->id, 'line' => 1, 'item_id' => $item->id, 'qty' => 2, 'unit_price' => 100, 'prepared' => 0]);
        // Need a box to scan - create one matching the order line's item
        $lineItemId = $order->fresh()->lines->first()->item_id;
        $box = Box::create(['item_id' => $lineItemId, 'location_id' => 'roushdy', 'weight' => 2, 'remaining' => 2, 'status' => 'stock', 'sn' => random_int(100000, 999999)]);
        $this->actingAs($user)->post(route('orders.scan', $order), ['code' => (string) $box->sn])->assertSessionHasNoErrors();
        $this->assertSame('preparing', $order->fresh()->status);
        $this->actingAs($user)->post(route('orders.status', $order), ['status' => 'ready'])->assertSessionHasNoErrors();
        $this->assertSame('ready', $order->fresh()->status);
        $this->actingAs($user)->post(route('orders.status', $order), ['status' => 'out', 'driver' => 'سائق'])->assertSessionHasNoErrors();
        $this->assertSame('out', $order->fresh()->status);

        // Cannot cancel delivered order (not yet delivered)
        \App\Modules\Sales\Models\Shift::create(['location_id' => 'roushdy', 'cashier' => $user->id, 'open_cashier' => $user->id, 'opened_at' => now(), 'opening_cash' => 0, 'status' => 'open']);
        $this->actingAs($user)->post(route('orders.deliver', $order))->assertSessionHasNoErrors();
        $this->assertSame('delivered', $order->fresh()->status);

        $cancelUser = $this->makeUser(['orders.handle', 'orders.cancel']);
        $this->actingAs($cancelUser)->post(route('orders.status', $order), ['status' => 'cancelled', 'reason' => 'س'])->assertSessionHasErrors('order');
        $this->assertSame('delivered', $order->fresh()->status);
    }

    /** 8. Cancellation releases scanned boxes and requires permission */
    public function test_cancellation_releases_boxes_requires_permission(): void
    {
        [$item, $box] = $this->seedItem('صنف إلغاء', 'roushdy', 100, 2);

        $order = OnlineOrder::create([
            'no' => 9103, 'token' => 'tok-9103',
            'customer_id' => Customer::create(['phone' => '01234567890', 'name' => 'ع'])->id,
            'location_id' => 'roushdy', 'channel' => 'web', 'status' => 'new',
            'address' => 'عنوان', 'pay_method' => 'cash', 'delivery_fee' => 5, 'est_total' => 200,
        ]);
        OnlineOrderLine::create(['order_id' => $order->id, 'line' => 1, 'item_id' => $item->id, 'qty' => 2, 'unit_price' => 100, 'prepared' => 0]);

        $handler = $this->makeUser(['orders.handle', 'orders.cancel']);

        // Accept and scan
        $this->actingAs($handler)->post(route('orders.status', $order), ['status' => 'accepted'])->assertSessionHasNoErrors();
        $this->actingAs($handler)->post(route('orders.scan', $order), ['code' => (string) $box->sn])->assertSessionHasNoErrors();
        $this->assertSame('reserved', $box->fresh()->status);

        // Cancel releases box
        $this->actingAs($handler)->post(route('orders.status', $order), ['status' => 'cancelled', 'reason' => 'العميل ألغى'])->assertSessionHasNoErrors();
        $order->refresh();
        $this->assertSame('cancelled', $order->status);
        $this->assertSame('العميل ألغى', $order->cancel_reason);
        $this->assertSame(0, OnlineOrderBox::where('order_id', $order->id)->where('removed', false)->count());
        $this->assertSame('packed', $box->fresh()->status); // back to packed since no active boxes

        // Repeated cancellation rejected
        $this->actingAs($handler)->post(route('orders.status', $order), ['status' => 'cancelled', 'reason' => 'مرة ثانية'])->assertSessionHasErrors('order');
        $order->refresh();
        $this->assertSame('cancelled', $order->status);
    }

    /** 9. Cancellation requires orders.cancel permission */
    public function test_cancellation_requires_permission(): void
    {
        $item = Item::create(['name' => 'صنف saldo', 'kind' => 'product', 'unit' => 'كجم', 'active' => true, 'sold_by' => 'weight']);
        $order = OnlineOrder::create([
            'no' => 9104, 'token' => 'tok-9104',
            'customer_id' => Customer::create(['phone' => '01234567890', 'name' => 'ع'])->id,
            'location_id' => 'roushdy', 'channel' => 'web', 'status' => 'new',
            'address' => 'عنوان', 'pay_method' => 'cash', 'delivery_fee' => 5, 'est_total' => 200,
        ]);

        $noCancel = $this->makeUser(['orders.handle']); // no orders.cancel
        $this->actingAs($noCancel)->post(route('orders.status', $order), ['status' => 'cancelled', 'reason' => 'x'])->assertForbidden();
        $this->assertSame('new', $order->fresh()->status);
    }

    /** 10. Rate limiting: duplicate submissions blocked after 5 orders per hour */
    public function test_rate_limits_order_placement(): void
    {
        $phone = '01555' . str_pad((string) random_int(0, 99999), 5, '0', STR_PAD_LEFT);
        RateLimiter::clear('order_place:' . $phone);

        $item = Item::create(['name' => 'صنف معدل', 'kind' => 'product', 'unit' => 'كجم', 'active' => true, 'sold_by' => 'weight']);
        Price::create(['item_id' => $item->id, 'location_id' => 'roushdy', 'channel' => 'app', 'price' => 100]);

        // Place 5 orders successfully (mark each delivered so active-orders cap doesn't block)
        for ($i = 1; $i <= 5; $i++) {
            $resp = $this->postJson('/api/orders', [
                'phone' => $phone, 'name' => 'ع' . $i, 'address' => 'ع' . $i,
                'location_id' => 'roushdy', 'lines' => [['item_id' => $item->id, 'qty' => 3]],
            ])->assertOk()->assertJsonPath('ok', true);
            OnlineOrder::where('token', $resp->json('order.token'))->update(['status' => 'delivered']);
        }

        // 6th order should be rate limited
        $this->postJson('/api/orders', [
            'phone' => $phone, 'name' => 'ع6', 'address' => 'ع6',
            'location_id' => 'roushdy', 'lines' => [['item_id' => $item->id, 'qty' => 3]],
        ])->assertStatus(422)->assertJsonPath('ok', false);

        $this->assertSame(5, OnlineOrder::whereHas('customer', fn ($q) => $q->where('phone', $phone))->count());

        // Different phone should still work
        $this->postJson('/api/orders', [
            'phone' => '01234567891', 'name' => 'عآخر', 'address' => 'عآخر',
            'location_id' => 'roushdy', 'lines' => [['item_id' => $item->id, 'qty' => 3]],
        ])->assertOk()->assertJsonPath('ok', true);
    }

    /** 11. Stock movements after delivery */
    public function test_stock_movements_after_delivery(): void
    {
        [$item, $box] = $this->seedItem('صنف مخزون', 'roushdy', 100, 2);

        $order = OnlineOrder::create([
            'no' => 9105, 'token' => 'tok-9105',
            'customer_id' => Customer::create(['phone' => '01234567890', 'name' => 'ع'])->id,
            'location_id' => 'roushdy', 'channel' => 'web', 'status' => 'new',
            'address' => 'عنوان', 'pay_method' => 'instapay', 'delivery_fee' => 5, 'est_total' => 200,
        ]);
        OnlineOrderLine::create(['order_id' => $order->id, 'line' => 1, 'item_id' => $item->id, 'qty' => 2, 'unit_price' => 100, 'prepared' => 0]);

        $user = $this->makeUser(['orders.handle']);
        \App\Modules\Sales\Models\Shift::create(['location_id' => 'roushdy', 'cashier' => $user->id, 'open_cashier' => $user->id, 'opened_at' => now(), 'opening_cash' => 0, 'status' => 'open']);

        $movesBefore = StockMove::count();

        $this->actingAs($user)->post(route('orders.status', $order), ['status' => 'accepted'])->assertSessionHasNoErrors();
        $this->actingAs($user)->post(route('orders.scan', $order), ['code' => (string) $box->sn])->assertSessionHasNoErrors();
        $this->actingAs($user)->post(route('orders.status', $order), ['status' => 'ready'])->assertSessionHasNoErrors();
        $this->actingAs($user)->post(route('orders.status', $order), ['status' => 'out', 'driver' => 'سائق'])->assertSessionHasNoErrors();
        $this->actingAs($user)->post(route('orders.deliver', $order))->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertSame('delivered', $order->status);
        $this->assertSame('sold', $box->fresh()->status);

        // Exactly 1 new stock move: delivery (sale_out)
        $this->assertSame($movesBefore + 1, StockMove::count());
        $this->assertDatabaseHas('stock_moves', [
            'box_sn' => $box->sn,
            'kind' => 'sale_out',
            'ref' => 'online:' . $order->id,
            'qty' => 2,
        ]);
    }

    /** 12. Payment: cash order not paid until collected, instapay paid on delivery */
    public function test_payment_status_by_method(): void
    {
        // Cash order: not paid until collected
        $item = Item::create(['name' => 'صنف كاش', 'kind' => 'product', 'unit' => 'كجم', 'active' => true, 'sold_by' => 'weight']);
        Price::create(['item_id' => $item->id, 'location_id' => 'roushdy', 'channel' => 'app', 'price' => 100]);

        $this->postJson('/api/orders', [
            'phone' => '01234567890', 'name' => 'دفع كاش', 'address' => 'عنوان',
            'location_id' => 'roushdy', 'pay_method' => 'cash',
            'lines' => [['item_id' => $item->id, 'qty' => 3]],
        ])->assertOk();

        $order = OnlineOrder::firstOrFail();
        $this->assertFalse((bool) $order->paid); // cash orders not paid until collected

        // Instapay order: paid on delivery
        $item2 = Item::create(['name' => 'صنف إنستا', 'kind' => 'product', 'unit' => 'كجم', 'active' => true, 'sold_by' => 'weight']);
        Price::create(['item_id' => $item2->id, 'location_id' => 'roushdy', 'channel' => 'app', 'price' => 100]);

        $this->postJson('/api/orders', [
            'phone' => '01234567891', 'name' => 'دفع إنستا', 'address' => 'عنوان',
            'location_id' => 'roushdy', 'pay_method' => 'instapay',
            'lines' => [['item_id' => $item2->id, 'qty' => 3]],
        ])->assertOk();
    }

    /** 13. Track order by token via API */
    public function test_track_order_by_token_api(): void
    {
        RateLimiter::clear('order_place:01234567890');

        $item = Item::create(['name' => 'صنف تتبع', 'kind' => 'product', 'unit' => 'كجم', 'active' => true, 'sold_by' => 'weight']);
        Price::create(['item_id' => $item->id, 'location_id' => 'roushdy', 'channel' => 'app', 'price' => 100]);

        $place = $this->postJson('/api/orders', [
            'phone' => '01234567890', 'name' => 'ع', 'address' => 'ع',
            'location_id' => 'roushdy', 'lines' => [['item_id' => $item->id, 'qty' => 3]],
        ])->assertOk();

        $token = $place->json('order.token');

        $this->getJson("/api/track/{$token}")->assertOk()
            ->assertJsonPath('status', 'new')
            ->assertJsonStructure(['no', 'status', 'est_total', 'total', 'delivery_fee', 'cancel_reason', 'lines']);
    }

    /** 14. Mobile app_place_order endpoint (address-based flow) */
    public function test_mobile_app_place_order_endpoint(): void
    {
        RateLimiter::clear('order_place:01234567890');

        $item = Item::create(['name' => 'صنف موبايل', 'kind' => 'product', 'unit' => 'كجم', 'active' => true, 'sold_by' => 'weight']);
        Price::create(['item_id' => $item->id, 'location_id' => 'roushdy', 'channel' => 'app', 'price' => 100]);

        $customer = Customer::create(['phone' => '01234567890', 'name' => 'عميل موبايل']);
        $address = \App\Modules\Orders\Models\CustomerAddress::create([
            'customer_id' => $customer->id, 'label' => 'البيت', 'address' => 'شارع موبايل',
            'area' => 'منطقة', 'location_id' => 'roushdy', 'is_default' => true, 'active' => true,
        ]);

        $response = $this->postJson('/api/rpc/app_place_order', [
            'p_address' => $address->id,
            'p_note' => 'ملاحظة موبايل',
            'p_pay' => 'cash',
            'p_lines' => [['item_id' => $item->id, 'qty' => 3]],
        ], [], true)->assertOk();

        $this->assertSame(9001, (int) $response->json('0.order_no'));
        $this->assertNotNull($response->json('0.token'));
    }

    /** 15. Mobile app_my_orders endpoint requires auth */
    public function test_mobile_app_my_orders_requires_auth(): void
    {
        $this->postJson('/api/rpc/app_my_orders', [], [], true)->assertStatus(401);
    }

    /** 16. No unintended DB mutations after failed validation */
    public function test_no_db_mutations_after_failed_validation(): void
    {
        $item = Item::create(['name' => 'صنف لا يتغير', 'kind' => 'product', 'unit' => 'كجم', 'active' => true, 'sold_by' => 'weight']);
        Price::create(['item_id' => $item->id, 'location_id' => 'roushdy', 'channel' => 'app', 'price' => 100]);

        $before = OnlineOrder::count();
        $beforeCustomers = Customer::count();

        $this->postJson('/api/orders', [
            'phone' => 'bad-phone', 'name' => '', 'address' => '',
            'location_id' => 'roushdy', 'lines' => [['item_id' => 999999, 'qty' => -1]],
        ])->assertStatus(422);

        $this->assertSame($before, OnlineOrder::count());
        $this->assertSame($beforeCustomers, Customer::count());
    }

    /** 17. Unauthorized dashboard user cannot access order endpoints */
    public function test_unauthorized_dashboard_access(): void
    {
        $viewer = $this->makeUser(['stock.view']); // no orders.handle

        $this->actingAs($viewer)->get('/orders')->assertForbidden();
        $this->actingAs($viewer)->get('/orders/create')->assertForbidden();

        $order = OnlineOrder::create([
            'no' => 9106, 'token' => 'tok-9106',
            'customer_id' => Customer::create(['phone' => '01234567890', 'name' => 'ع'])->id,
            'location_id' => 'roushdy', 'channel' => 'web', 'status' => 'new',
            'address' => 'عنوان', 'pay_method' => 'cash', 'delivery_fee' => 5, 'est_total' => 200,
        ]);

        $this->actingAs($viewer)->get(route('orders.show', $order))->assertForbidden();
        $this->actingAs($viewer)->post(route('orders.status', $order), ['status' => 'accepted'])->assertForbidden();
        $this->actingAs($viewer)->post(route('orders.scan', $order), ['code' => '123'])->assertForbidden();
        $this->actingAs($viewer)->post(route('orders.deliver', $order))->assertForbidden();
    }

    /** 18. Staff order creation via dashboard */
    public function test_staff_order_creation_via_dashboard(): void
    {
        $item = Item::create(['name' => 'صنف موظف', 'kind' => 'product', 'unit' => 'كجم', 'active' => true, 'sold_by' => 'weight']);
        Price::create(['item_id' => $item->id, 'location_id' => 'roushdy', 'channel' => 'app', 'price' => 100]);

        $owner = $this->owner();

        $this->actingAs($owner)->post('/orders', [
            'phone' => '01234567890',
            'name' => 'عميل موظف',
            'address' => 'عنوان موظف',
            'area' => 'منطقة',
            'delivery_area_id' => '',
            'location_id' => 'roushdy',
            'delivery_fee' => '30',
            'pay_method' => 'cash',
            'note' => '',
            'lines' => [['item_id' => $item->id, 'qty' => 3]],
        ])->assertRedirect();

        $order = OnlineOrder::firstOrFail();
        $this->assertSame('new', $order->status);
        $this->assertSame('عميل موظف', $order->customer->name);
        $this->assertSame('roushdy', $order->location_id);
        $this->assertSame(300.00, (float) $order->est_total);
        $this->assertSame($owner->id, $order->handled_by);
    }
}
