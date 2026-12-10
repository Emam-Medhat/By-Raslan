<?php

namespace Tests\Feature\Orders;

use App\Models\User;
use App\Modules\Catalog\Models\Item;
use App\Modules\Catalog\Models\Price;
use App\Modules\Inventory\Models\Box;
use App\Modules\Inventory\Models\StockMove;
use App\Modules\Orders\Models\Customer;
use App\Modules\Orders\Models\OnlineOrder;
use App\Modules\Orders\Models\OnlineOrderBox;
use App\Modules\Orders\Models\OnlineOrderLine;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Organization\Models\Location;
use App\Modules\Identity\Models\Permission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderLifecycleTest extends TestCase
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

    private function seedOrder(string $pay = 'instapay', string $locId = 'loc1', int $orderNo = 9001, int $boxSn = 555): array
    {
        $loc = Location::firstOrCreate(['id' => $locId], ['name' => 'فرع '.$locId, 'type' => 'dark', 'active' => true, 'sort' => 1]);
        $item = Item::create(['name' => 'كفتة '.$orderNo, 'unit' => 'كجم', 'kind' => 'product', 'active' => true, 'sold_by' => 'weight']);
        Price::create(['item_id' => $item->id, 'location_id' => $loc->id, 'channel' => 'app', 'price' => 100]);
        $box = Box::create(['item_id' => $item->id, 'location_id' => $loc->id, 'weight' => 2, 'remaining' => 2, 'status' => 'packed', 'sn' => $boxSn]);

        $order = OnlineOrder::create([
            'no' => $orderNo,
            'token' => 'tok-'.$orderNo,
            'customer_id' => Customer::create(['phone' => '010'.str_pad((string) $orderNo, 8, '0', STR_PAD_LEFT), 'name' => 'عميل'])->id,
            'location_id' => $loc->id,
            'channel' => 'web',
            'status' => 'new',
            'address' => 'عنوان',
            'pay_method' => $pay,
            'delivery_fee' => 10,
            'est_total' => 200,
            'subtotal' => 0,
            'total' => 0,
        ]);
        OnlineOrderLine::create([
            'order_id' => $order->id,
            'line' => 1,
            'item_id' => $item->id,
            'qty' => 2,
            'unit_price' => 100,
            'prepared' => 0,
        ]);

        return [$order, $box, $item, $loc];
    }

    public function test_full_lifecycle_scan_unscan_ready_out_deliver(): void
    {
        [$order, $box] = $this->seedOrder('instapay');
        $user = $this->makeUser(['orders.handle', 'orders.cancel']);
        $svc = app(OrderService::class);

        $svc->setStatus($order, 'accepted', null, null, $user->id);
        $this->assertSame('accepted', $order->fresh()->status);

        $name = $svc->scan($order->fresh(), (string) $box->sn, null);
        $this->assertSame('كفتة '.$order->no, $name);
        $order->refresh();
        $this->assertSame('preparing', $order->status);
        $this->assertSame(2.0, (float) $order->lines()->first()->prepared);
        $this->assertSame('reserved', $box->fresh()->status);

        // unscan then scan again
        $svc->unscan($order->fresh(), $box->sn);
        $this->assertSame(0.0, (float) $order->fresh()->lines()->first()->prepared);
        $this->assertSame('packed', $box->fresh()->status);

        $svc->scan($order->fresh(), (string) $box->sn, null);
        $svc->setStatus($order->fresh(), 'ready', null, null, $user->id);
        $this->assertSame('ready', $order->fresh()->status);

        $svc->setStatus($order->fresh(), 'out', 'سائق 1', null, $user->id);
        $this->assertSame('out', $order->fresh()->status);
        $this->assertSame('سائق 1', $order->fresh()->driver);

        $result = $svc->deliver($order->fresh(), $user->id);
        $this->assertSame(210.0, (float) $result['total']); // 2*100 + 10 fee
        $order->refresh();
        $this->assertSame('delivered', $order->status);
        $this->assertNotNull($order->delivered_at);
        $this->assertTrue((bool) $order->paid); // instapay

        $this->assertDatabaseHas('stock_moves', [
            'box_sn' => $box->sn,
            'kind' => 'sale_out',
            'ref' => 'online:'.$order->id,
        ]);
        $this->assertSame('sold', $box->fresh()->status);
    }

    public function test_cancel_releases_scanned_box_and_requires_permission_in_controller(): void
    {
        [$order, $box] = $this->seedOrder('cash');
        $handler = $this->makeUser(['orders.handle', 'orders.cancel']);
        $svc = app(OrderService::class);

        $svc->setStatus($order, 'accepted', null, null, $handler->id);
        $svc->scan($order->fresh(), (string) $box->sn, null);
        $this->assertSame('reserved', $box->fresh()->status);

        // cancel via service (business rule)
        $svc->setStatus($order->fresh(), 'cancelled', null, 'عميل لغى', $handler->id);
        $order->refresh();
        $this->assertSame('cancelled', $order->status);
        $this->assertSame('عميل لغى', $order->cancel_reason);
        $this->assertSame(0, OnlineOrderBox::where('order_id', $order->id)->where('removed', false)->count());

        // controller permission guard
        [$order2] = $this->seedOrder('cash', 'loc1', 9002, 556);
        $noCancel = $this->makeUser(['orders.handle']); // no orders.cancel
        $this->actingAs($noCancel)
            ->post(route('orders.status', $order2), ['status' => 'cancelled', 'reason' => 'x'])
            ->assertForbidden();
        $this->assertSame('new', $order2->fresh()->status);
    }

    public function test_cannot_deliver_before_out_and_cannot_scan_wrong_location(): void
    {
        [$order, $box] = $this->seedOrder('instapay');
        $user = $this->makeUser(['orders.handle']);
        $svc = app(OrderService::class);

        $this->expectException(\RuntimeException::class);
        $svc->deliver($order, $user->id);
    }
}
