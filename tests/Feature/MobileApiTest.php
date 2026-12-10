<?php

namespace Tests\Feature;

use App\Modules\Catalog\Models\Item;
use App\Modules\Catalog\Models\Price;
use App\Modules\Orders\Models\Customer;
use App\Modules\Organization\Models\Location;
use App\Modules\Settings\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MobileApiTest extends TestCase
{
    use RefreshDatabase;

    private function seedBranch(): string
    {
        $loc = Location::create(['id' => 'loc1', 'name' => 'فرع', 'type' => 'dark', 'active' => true, 'sort' => 1]);
        $svc = app(\App\Modules\Settings\Services\SettingsService::class);
        $svc->set('online.open', true);
        $svc->set('online.min_order', 0);
        $svc->set('online.delivery_fee', ['loc1' => 10]);
        $svc->set('online.weight_note', 'ملاحظة وزن');
        $svc->set('app.test_mode', true);
        return $loc->id;
    }

    public function test_app_config_returns_branches_and_settings(): void
    {
        $this->seedBranch();
        $res = $this->postJson('/api/rpc/app_config', []);
        $res->assertOk();
        $res->assertJsonPath('test_mode', true);
        $res->assertJsonPath('note', 'ملاحظة وزن');
        $res->assertJsonPath('branches.0.id', 'loc1');
    }

    public function test_app_menu_returns_priced_items(): void
    {
        $this->seedBranch();
        $item = Item::create(['name' => 'كفتة', 'unit' => 'كجم', 'kind' => 'product', 'active' => true, 'sold_by' => 'weight']);
        Price::create(['item_id' => $item->id, 'location_id' => 'loc1', 'channel' => 'app', 'price' => 120]);

        $res = $this->postJson('/api/rpc/app_menu', ['p_loc' => 'loc1']);
        $res->assertOk();
        $res->assertJsonPath('0.item_id', $item->id);
        $res->assertJsonPath('0.name', 'كفتة');
        $res->assertJsonPath('0.sold_by', 'weight');
        $this->assertEquals(120.0, (float) $res->json('0.price'));
    }

    public function test_otp_verify_issues_token_and_me_works(): void
    {
        $this->seedBranch();
        // create OTP row directly (bypass SMS)
        $phone = '01012345678';
        DB::table('customer_otps')->insert([
            'phone' => $phone,
            'code_hash' => hash('sha256', '123456'),
            'expires_at' => now()->addMinutes(10),
            'attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $res = $this->postJson('/api/auth/verify-otp', ['phone' => $phone, 'token' => '123456']);
        $res->assertOk();
        $token = $res->json('token');
        $this->assertNotEmpty($token);
        $this->assertSame($phone, $res->json('customer.phone'));

        $me = $this->postJson('/api/rpc/app_me', [], ['Authorization' => 'Bearer '.$token]);
        $me->assertOk();
        $me->assertJsonPath('phone', $phone);
    }

    public function test_save_name_and_address_and_my_orders_auth(): void
    {
        $this->seedBranch();
        $customer = Customer::create(['phone' => '01099999999', 'name' => '']);
        $plain = 'testtoken123';
        DB::table('customer_auth_tokens')->insert([
            'customer_id' => $customer->id,
            'token_hash' => hash('sha256', $plain),
            'device' => 'test',
            'last_used_at' => now(),
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $h = ['Authorization' => 'Bearer '.$plain];

        $this->postJson('/api/rpc/app_save_name', ['p_name' => 'أحمد'], $h)->assertOk();
        $this->assertSame('أحمد', $customer->fresh()->name);

        $addr = $this->postJson('/api/rpc/app_save_address', [
            'p_label' => 'البيت', 'p_area' => 'مصر الجديدة', 'p_address' => 'شارع 1', 'p_loc' => 'loc1', 'p_default' => true,
        ], $h);
        $addr->assertOk();
        $addrId = $addr->json();
        $this->assertNotEmpty($addrId);

        $me = $this->postJson('/api/rpc/app_me', [], $h)->assertOk();
        $me->assertJsonPath('name', 'أحمد');
        $this->assertCount(1, $me->json('addresses'));

        $orders = $this->postJson('/api/rpc/app_my_orders', [], $h)->assertOk();
        $this->assertIsArray($orders->json());
    }

    public function test_track_order_requires_valid_token(): void
    {
        $res = $this->postJson('/api/rpc/track_order', ['p_token' => 'nope']);
        $res->assertStatus(404);
    }
}
