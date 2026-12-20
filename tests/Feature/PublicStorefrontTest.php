<?php

namespace Tests\Feature;

use App\Modules\Catalog\Models\Item;
use App\Modules\Catalog\Models\Price;
use App\Modules\Identity\Database\Seeders\IdentitySeeder;
use App\Modules\Organization\Database\Seeders\OrganizationSeeder;
use App\Modules\Organization\Models\Location;
use App\Modules\Settings\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicStorefrontTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(IdentitySeeder::class);
        $this->seed(OrganizationSeeder::class);

        // Ensure online ordering is open for public page tests
        app(\App\Modules\Settings\Services\SettingsService::class)->set('online.open', true);
        app(\App\Modules\Settings\Services\SettingsService::class)->set('online.min_order', 0);
    }

    /** Public order page renders with branches and menu items. */
    public function test_public_order_page_renders_with_branches_and_menu(): void
    {
        $loc = Location::firstOrFail();
        $item = Item::create(['name' => 'صنف متجر', 'kind' => 'product', 'unit' => 'كجم', 'active' => true, 'sold_by' => 'weight']);
        Price::create(['item_id' => $item->id, 'location_id' => $loc->id, 'channel' => 'app', 'price' => 25]);

        $this->get('/order')
            ->assertOk()
            ->assertSee('اطلب أونلاين');
    }

    /** /menu redirects to public order page. */
    public function test_menu_redirects_to_public_order(): void
    {
        $this->get('/menu')->assertRedirect(route('public.order'));
    }

    /** /branches redirects to public order page. */
    public function test_branches_redirects_to_public_order(): void
    {
        $this->get('/branches')->assertRedirect(route('public.order'));
    }

    /** /track (without token) redirects to public order page. */
    public function test_track_home_redirects_to_public_order(): void
    {
        $this->get('/track')->assertRedirect(route('public.order'));
    }

    /** /t/{token} shows tracking page for a placed order. */
    public function test_track_page_shows_order_status(): void
    {
        $loc = Location::firstOrFail();
        $item = Item::create(['name' => 'صنف تتبع', 'kind' => 'product', 'unit' => 'كجم', 'active' => true, 'sold_by' => 'weight']);
        Price::create(['item_id' => $item->id, 'location_id' => $loc->id, 'channel' => 'app', 'price' => 25]);

        $resp = $this->postJson('/api/orders', [
            'phone' => '01234567890', 'name' => 'عميل تتبع', 'address' => 'عنوان',
            'location_id' => $loc->id, 'delivery_fee' => 10, 'pay_method' => 'cash',
            'lines' => [['item_id' => $item->id, 'qty' => 2]],
        ])->assertOk()->assertJsonPath('ok', true);

        $token = $resp->json('order.token');
        $this->get("/t/{$token}")->assertOk()->assertSee('تتبع');
    }

    /** /api/branches returns list of active branches. */
    public function test_api_branches_returns_active_locations(): void
    {
        $loc = Location::firstOrFail();
        $this->get('/api/branches')->assertOk()->assertJsonStructure([0 => ['id', 'name', 'fee', 'min_order', 'open']]);
    }

    /** /api/menu returns priced items for a location. */
    public function test_api_menu_returns_priced_items(): void
    {
        $loc = Location::firstOrFail();
        $item = Item::create(['name' => 'صنف قائمة', 'kind' => 'product', 'unit' => 'كجم', 'active' => true, 'sold_by' => 'weight']);
        Price::create(['item_id' => $item->id, 'location_id' => $loc->id, 'channel' => 'app', 'price' => 25]);

        $this->get('/api/menu?location=' . $loc->id)
            ->assertOk()
            ->assertJsonStructure([0 => ['item_id', 'name', 'price', 'sold_by']]);
    }

    /** Root path redirects authenticated users to dashboard, guests to login. */
    public function test_root_redirects_appropriately(): void
    {
        $this->get('/')->assertRedirect(route('login'));
    }

    /** /soon page renders. */
    public function test_soon_page_renders(): void
    {
        $this->get('/soon')->assertOk();
    }
}
