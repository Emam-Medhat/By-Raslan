<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Catalog\Models\Item;
use App\Modules\Catalog\Models\Price;
use App\Modules\Identity\Database\Seeders\IdentitySeeder;
use App\Modules\Orders\Models\Customer;
use App\Modules\Orders\Models\OnlineOrder;
use App\Modules\Orders\Models\OnlineOrderLine;
use App\Modules\Orders\Services\OrderCollectionService;
use App\Modules\Organization\Database\Seeders\OrganizationSeeder;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Sales\Models\Shift;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class P0RemainingTest extends TestCase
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

    public function test_receive_page_renders_array_snapshot_checks(): void
    {
        $owner = $this->owner();
        $item = Item::create(['name' => 'صنف استلام', 'kind' => 'raw', 'unit' => 'كجم', 'active' => true]);
        $this->actingAs($owner)->post('/purchasing/suppliers', ['name' => 'مورد استلام'])->assertSessionHasNoErrors();
        $supplierId = \App\Modules\Purchasing\Models\Supplier::firstOrFail()->id;
        $this->actingAs($owner)->post('/purchasing', [
            'supplier_id' => $supplierId,
            'lines' => [['item_id' => $item->id, 'qty' => 10, 'price' => 5]],
        ])->assertSessionHasNoErrors();
        $po = PurchaseOrder::firstOrFail();
        $this->actingAs($owner)->post("/purchasing/specs/{$item->id}", [
            'checks' => ['اللون طبيعي'],
            'certs' => ['شهادة صحية'],
        ])->assertSessionHasNoErrors();

        $this->actingAs($owner)->get(route('purchasing.receive.page', $po))
            ->assertOk()
            ->assertSee('اللون طبيعي')
            ->assertSee('شهادة صحية');
        $this->actingAs($owner)->get(route('purchasing.show', $po))
            ->assertOk()
            ->assertSee('صنف استلام');
    }

    public function test_collection_works_for_out_order_without_prepared_boxes(): void
    {
        $owner = $this->owner();
        $locId = \App\Modules\Organization\Models\Location::whereIn('type', ['dark', 'shop'])->value('id') ?? 'roushdy';
        $item = Item::create(['name' => 'صنف طلب', 'kind' => 'product', 'unit' => 'كجم', 'active' => true, 'sold_by' => 'weight']);
        Price::create(['item_id' => $item->id, 'location_id' => $locId, 'channel' => 'app', 'price' => 20]);

        $customer = Customer::create(['phone' => '01000001111', 'name' => 'عميل']);
        $order = OnlineOrder::create([
            'no' => 9903, 'token' => 'tok-p0-9903', 'customer_id' => $customer->id,
            'location_id' => $locId, 'channel' => 'web', 'status' => 'out',
            'address' => 'عنوان', 'pay_method' => 'cash', 'delivery_fee' => 7.25,
            'est_total' => 47.25, 'subtotal' => 40, 'total' => 47.25,
        ]);
        OnlineOrderLine::create([
            'order_id' => $order->id, 'line' => 1, 'item_id' => $item->id,
            'qty' => 2, 'unit_price' => 20, 'prepared' => 0,
        ]);
        Shift::create([
            'location_id' => $locId, 'cashier' => $owner->id, 'open_cashier' => $owner->id,
            'opened_at' => now(), 'opening_cash' => 0, 'status' => 'open',
        ]);

        app(OrderCollectionService::class)->collect($order, 'cash', 47.25, $owner->id, true);

        $order->refresh();
        $this->assertSame('delivered', $order->status);
        $this->assertNotNull($order->collected_at);
        $this->assertDatabaseHas('sale_lines', ['item_id' => $item->id]);
    }

    public function test_shop_redirects_to_unified_order_page(): void
    {
        $this->get('/shop')->assertRedirect(route('public.order'));
        $this->get('/menu')->assertRedirect(route('public.order'));
    }
}
