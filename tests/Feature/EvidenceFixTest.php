<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Item;
use App\Modules\Identity\Database\Seeders\IdentitySeeder;
use App\Modules\Organization\Database\Seeders\OrganizationSeeder;
use App\Modules\Organization\Models\Location;
use App\Modules\Trips\Models\Trip;
use App\Modules\Trips\Services\TripService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EvidenceFixTest extends TestCase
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

    public function test_stock_count_notes_persist_and_show(): void
    {
        $owner = $this->owner();
        $loc = Location::whereIn('type', ['dark', 'shop'])->firstOrFail();

        $this->actingAs($owner)->post('/stock-counts', [
            'location_id' => $loc->id,
            'notes' => 'ملاحظة جرد تجريبية',
        ])->assertSessionHasNoErrors();

        $count = \App\Modules\Inventory\Models\StockCount::firstOrFail();
        $this->assertSame('ملاحظة جرد تجريبية', $count->notes);

        $this->actingAs($owner)->get(route('stock-counts.show', $count))
            ->assertOk()
            ->assertSee('ملاحظة جرد تجريبية');
    }

    public function test_trip_arrive_then_close_transitions(): void
    {
        $svc = app(TripService::class);
        $trip = Trip::create(['no' => 991, 'truck' => 'T-1', 'driver' => 'سائق', 'status' => 'loading', 'created_by' => $this->owner()->id]);

        try {
            $svc->arrive($trip->id);
            $this->fail('arrive from loading should throw');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('خرجت', $e->getMessage());
        }

        $trip->update(['status' => 'out', 'left_at' => now()]);
        $svc->arrive($trip->id);
        $this->assertSame('arrived', $trip->fresh()->status);

        $svc->close($trip->id);
        $this->assertSame('done', $trip->fresh()->status);
    }

    public function test_stock_adjust_writes_audit_log(): void
    {
        $owner = $this->owner();
        $item = Item::create(['name' => 'صنف تدقيق', 'kind' => 'raw', 'unit' => 'كجم', 'active' => true]);
        $loc = Location::whereIn('type', ['dark', 'shop'])->firstOrFail();

        $this->actingAs($owner)->post('/stock/adjust', [
            'item_id' => $item->id, 'location_id' => $loc->id, 'qty' => 3, 'note' => 'تسوية تدقيق',
        ])->assertSessionHasNoErrors();

        $this->assertTrue(AuditLog::where('action', 'stock.adjust')->exists());
    }

    public function test_transfer_create_has_blank_placeholders(): void
    {
        $this->actingAs($this->owner())->get('/transfers/create')
            ->assertOk()
            ->assertSee('اختر موقع المصدر')
            ->assertSee('اختر موقع الوجهة');
    }

    public function test_cash_transfers_index_shows_open_shift_picker(): void
    {
        $this->actingAs($this->owner())->get('/cash-transfers')
            ->assertOk()
            ->assertSee('تحويل نقدي جديد')
            ->assertSee('اختر وردية مفتوحة');
    }
}
