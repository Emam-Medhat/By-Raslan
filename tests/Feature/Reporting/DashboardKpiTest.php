<?php

namespace Tests\Feature\Reporting;

use App\Models\User;
use App\Modules\Catalog\Models\Item;
use App\Modules\Catalog\Models\Price;
use App\Modules\Inventory\Models\Box;
use App\Modules\Production\Models\ProdOrder;
use App\Modules\Sales\Models\Sale;
use App\Modules\Sales\Models\SaleLine;
use App\Modules\Transfers\Models\Transfer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DashboardKpiTest extends TestCase
{
    use RefreshDatabase;

    private function makeOwner(): User
    {
        return User::factory()->create(['is_owner' => true, 'active' => true, 'phone' => '01000000001']);
    }

    public function test_dashboard_shows_today_kpis_like_next_reference(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00', 'Africa/Cairo'));
        $owner = $this->makeOwner();

        $loc = \App\Modules\Organization\Models\Location::create(['id' => 'loc1', 'name' => 'فرع', 'type' => 'dark', 'active' => true, 'sort' => 1]);
        \App\Modules\Organization\Models\Location::create(['id' => 'loc2', 'name' => 'فرع2', 'type' => 'dark', 'active' => true, 'sort' => 2]);

        $shift = \App\Modules\Sales\Models\Shift::create([
            'location_id' => $loc->id,
            'cashier' => $owner->id,
            'opened_at' => Carbon::now('Africa/Cairo')->subHours(3),
            'opening_cash' => 0,
            'status' => 'open',
            'open_cashier' => $owner->id,
        ]);

        Sale::create([
            'no' => 1,
            'location_id' => 'loc1',
            'shift_id' => $shift->id,
            'cashier' => $owner->id,
            'at' => Carbon::now('Africa/Cairo')->subHours(2),
            'subtotal' => 150,
            'total' => 150,
            'paid_cash' => 150,
            'paid_card' => 0,
            'change' => 0,
            'discount' => 0,
        ]);
        // yesterday sale must NOT be counted in "today"
        Sale::create([
            'no' => 2,
            'location_id' => 'loc1',
            'shift_id' => $shift->id,
            'cashier' => $owner->id,
            'at' => Carbon::now('Africa/Cairo')->subDay()->setTime(12, 0),
            'subtotal' => 999,
            'total' => 999,
            'paid_cash' => 999,
            'paid_card' => 0,
            'change' => 0,
            'discount' => 0,
        ]);

        $item = Item::create(['name' => 'صنف', 'unit' => 'كجم', 'kind' => 'product', 'active' => true, 'sold_by' => 'weight']);
        Box::create(['item_id' => $item->id, 'location_id' => 'loc1', 'weight' => 1, 'status' => 'packed', 'packed_at' => Carbon::now('Africa/Cairo')->subHour()]);
        Box::create(['item_id' => $item->id, 'location_id' => 'loc1', 'weight' => 1, 'status' => 'packed', 'packed_at' => Carbon::now('Africa/Cairo')->subDay()]);

        Transfer::create(['no' => 1, 'from_loc' => 'loc1', 'to_loc' => 'loc2', 'status' => 'transit', 'sent_by' => $owner->id, 'sent_at' => now()]);
        Transfer::create(['no' => 2, 'from_loc' => 'loc1', 'to_loc' => 'loc2', 'status' => 'received', 'sent_by' => $owner->id, 'sent_at' => now()]);

        ProdOrder::create(['no' => 1, 'item_id' => $item->id, 'qty' => 10, 'due' => now()->toDateString(), 'status' => 'planned']);
        ProdOrder::create(['no' => 2, 'item_id' => $item->id, 'qty' => 5, 'due' => now()->toDateString(), 'status' => 'running']);
        ProdOrder::create(['no' => 3, 'item_id' => $item->id, 'qty' => 5, 'due' => now()->toDateString(), 'status' => 'done']);

        $res = $this->actingAs($owner)->get(route('dashboard'));
        $res->assertOk();
        // Same KPIs as Next dashboard (Cairo day): today sales, packed today, transfers in transit, open prod orders.
        $res->assertSee('مبيعات اليوم');
        $res->assertSee('علب مغلفة اليوم');
        $res->assertSee('تحويلات في الطريق');
        $res->assertSee('أوامر الإنتاج المفتوحة');

        // Exact KPI values passed to view (Cairo-day scoped)
        $res->assertViewHas('todaySales', 150.0);
        $res->assertViewHas('todaySalesCount', 1);
        $res->assertViewHas('yesterdaySales', 999.0);
        $res->assertViewHas('packedToday', 1);
        $res->assertViewHas('transfersInTransit', 1);
        $res->assertViewHas('openProdOrders', 2);

        Carbon::setTestNow();
    }
}
