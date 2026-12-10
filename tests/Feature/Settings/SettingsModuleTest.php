<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use App\Modules\Identity\Database\Seeders\IdentitySeeder;
use App\Modules\Identity\Models\Permission;
use App\Modules\Organization\Models\Location;
use App\Modules\Settings\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingsModuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(IdentitySeeder::class);
    }

    private function owner(): User
    {
        return User::where('is_owner', true)->firstOrFail();
    }

    private function makeUser(array $perms = []): User
    {
        $user = User::create([
            'name' => 'U '.uniqid(),
            'phone' => '01'.random_int(100000000, 999999999),
            'password' => 'password123',
            'active' => true,
        ]);
        foreach ($perms as $p) {
            Permission::firstOrCreate(['id' => $p], ['grp' => 'test', 'label' => $p]);
            $user->permissions()->attach($p, ['granted_by' => $this->owner()->id]);
        }
        return $user->fresh();
    }

    public function test_settings_page_renders_for_authorized_user(): void
    {
        $user = $this->makeUser(['settings.edit', 'nav.settings']);
        $this->actingAs($user)->get('/settings')->assertOk()->assertSee('الإعدادات')->assertSee('الطلبات أونلاين');
    }

    public function test_settings_page_forbidden_without_permission(): void
    {
        $user = $this->makeUser(['stock.view']);
        $this->actingAs($user)->get('/settings')->assertForbidden();
        $this->actingAs($user)->post('/settings', ['open' => '1'])->assertForbidden();
    }

    public function test_settings_update_persists_and_reflects_in_mobile_config_api(): void
    {
        $admin = $this->makeUser(['settings.edit', 'nav.settings']);
        Location::query()->delete();
        $dark = Location::create(['id' => 'dark-1', 'name' => 'دارك 1', 'type' => 'dark', 'active' => true, 'sort' => 1]);
        $shop = Location::create(['id' => 'shop-1', 'name' => 'فرع 1', 'type' => 'shop', 'active' => true, 'sort' => 2]);

        $res = $this->actingAs($admin)->post('/settings', [
            'open' => '1',
            'min' => '250',
            'late' => '30',
            'fee:dark-1' => '15',
            'fee:shop-1' => '20',
            'note' => 'ملاحظة اختبار الوزن',
            'test' => '1',
        ]);
        $res->assertRedirect();
        $res->assertSessionHas('status');

        // DB persistence
        $this->assertDatabaseHas('settings', ['key' => 'online.open']);
        $this->assertDatabaseHas('settings', ['key' => 'online.min_order']);
        $this->assertDatabaseHas('settings', ['key' => 'app.test_mode']);
        $this->assertSame('1', (string) Setting::where('key', 'online.open')->value('value'));
        $this->assertSame('250', (string) Setting::where('key', 'online.min_order')->value('value'));
        $this->assertSame('30', (string) Setting::where('key', 'online.late_minutes')->value('value'));
        $this->assertSame('ملاحظة اختبار الوزن', (string) Setting::where('key', 'online.weight_note')->value('value'));
        $this->assertStringContainsString('dark-1', (string) Setting::where('key', 'online.delivery_fee')->value('value'));

        // Mobile contract (both Expo apps use /api/rpc/app_config)
        $api = $this->postJson('/api/rpc/app_config', []);
        $api->assertOk();
        $api->assertJsonPath('test_mode', true);
        $api->assertJsonPath('note', 'ملاحظة اختبار الوزن');
        $api->assertJsonCount(2, 'branches');
        $api->assertJsonPath('branches.0.id', $dark->id);
        $api->assertJsonPath('branches.0.fee', 15);
        $api->assertJsonPath('branches.0.min_order', 250);
        $api->assertJsonPath('branches.0.open', true);
        $api->assertJsonPath('branches.1.id', $shop->id);
        $api->assertJsonPath('branches.1.fee', 20);

        // turn off
        $this->actingAs($admin)->post('/settings', [
            // open omitted => false
            'min' => '0',
            'late' => '45',
            'note' => '',
            // test omitted => false
        ])->assertRedirect();

        $api2 = $this->postJson('/api/rpc/app_config', []);
        $api2->assertOk();
        $api2->assertJsonPath('test_mode', false);
        $api2->assertJsonPath('branches.0.open', false);
        $this->assertEquals(0.0, (float) $api2->json('branches.0.min_order'));
    }

    public function test_invalid_settings_values_do_not_corrupt_existing_settings(): void
    {
        $admin = $this->makeUser(['settings.edit', 'nav.settings']);
        Setting::updateOrCreate(['key' => 'online.min_order'], ['value' => '100']);
        Setting::updateOrCreate(['key' => 'online.late_minutes'], ['value' => '45']);

        $this->actingAs($admin)->post('/settings', [
            'open' => '1',
            'min' => 'not-a-number',
            'late' => 'bad',
            'note' => 'ok',
        ])->assertSessionHasErrors(['min', 'late']);
        $this->assertSame('100', (string) Setting::where('key', 'online.min_order')->value('value'));
        $this->assertSame('45', (string) Setting::where('key', 'online.late_minutes')->value('value'));

        $this->actingAs($admin)->post('/settings', [
            'min' => '-1',
            'late' => '-5',
        ])->assertSessionHasErrors(['min', 'late']);

        $this->actingAs($admin)->post('/settings', [
            'min' => '10',
            'late' => '5',
            'fee:x' => '-2',
        ])->assertSessionHasErrors('delivery_fee');
        $this->assertSame('100', (string) Setting::where('key', 'online.min_order')->value('value'));
    }

    public function test_guest_cannot_access_settings(): void
    {
        $this->get('/settings')->assertRedirect('/login');
        $this->post('/settings', ['open' => '1'])->assertRedirect('/login');
    }
}
