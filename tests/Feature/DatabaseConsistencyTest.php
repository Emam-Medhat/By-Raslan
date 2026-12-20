<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Catalog\Models\Family;
use App\Modules\Catalog\Models\Item;
use App\Modules\Catalog\Models\ItemBarcode;
use App\Modules\Catalog\Models\Price;
use App\Modules\Identity\Database\Seeders\IdentitySeeder;
use App\Modules\Identity\Models\Permission;
use App\Modules\Identity\Models\Role;
use App\Modules\Inventory\Models\Box;
use App\Modules\Inventory\Models\StockMove;
use App\Modules\Organization\Database\Seeders\OrganizationSeeder;
use App\Modules\Organization\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DatabaseConsistencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(IdentitySeeder::class);
        $this->seed(OrganizationSeeder::class);
    }

    /** Every item belongs to a family or has null family, and has active flag. */
    public function test_item_model_has_valid_family_and_active(): void
    {
        $item = Item::create([
            'name' => 'صنف اتساق', 'kind' => 'product', 'unit' => 'كجم',
            'active' => true, 'sold_by' => 'weight',
        ]);
        $this->assertTrue($item->active);
        $this->assertNull($item->family_id);
        $this->assertSame('product', $item->kind);
    }

    /** Item barcode links to an existing item and has unique code. */
    public function test_item_barcode_links_to_item(): void
    {
        $item = Item::create(['name' => 'باركود', 'kind' => 'product', 'unit' => 'قطعة', 'active' => true]);
        $bc = ItemBarcode::create(['item_id' => $item->id, 'code' => '1234567890123']);
        $this->assertSame($item->id, $bc->item->id);
        $this->assertSame('1234567890123', $bc->code);
    }

    /** Price links to item and location with a positive price. */
    public function test_price_links_item_and_location(): void
    {
        $loc = Location::firstOrFail();
        $item = Item::create(['name' => 'سعر', 'kind' => 'product', 'unit' => 'كجم', 'active' => true]);
        $price = Price::create(['item_id' => $item->id, 'location_id' => $loc->id, 'channel' => 'app', 'price' => 25.50]);
        $this->assertSame($item->id, $price->item->id);
        $this->assertSame($loc->id, $price->location_id);
        $this->assertSame(25.50, (float) $price->price);
    }

    /** Box links to item and location with status and weight. */
    public function test_box_links_item_and_location(): void
    {
        $loc = Location::firstOrFail();
        $item = Item::create(['name' => 'علبة', 'kind' => 'product', 'unit' => 'كجم', 'active' => true]);
        $box = Box::create([
            'item_id' => $item->id, 'location_id' => $loc->id,
            'weight' => 5, 'remaining' => 5, 'status' => 'stock', 'sn' => 'SN-001',
        ]);
        $this->assertSame($item->id, $box->item->id);
        $this->assertSame($loc->id, $box->location->id);
        $this->assertSame('stock', $box->status);
    }

    /** StockMove links to item, location, and box. */
    public function test_stock_move_links_item_location_box(): void
    {
        $loc = Location::firstOrFail();
        $item = Item::create(['name' => 'حركة', 'kind' => 'product', 'unit' => 'كجم', 'active' => true]);
        $box = Box::create([
            'item_id' => $item->id, 'location_id' => $loc->id,
            'weight' => 5, 'remaining' => 5, 'status' => 'stock', 'sn' => 'SN-002',
        ]);
        $move = StockMove::create([
            'item_id' => $item->id, 'location_id' => $loc->id, 'box_sn' => $box->sn,
            'qty' => 5, 'kind' => 'receive', 'by' => null, 'at' => now(),
        ]);
        $this->assertSame($item->id, $move->item->id);
        $this->assertSame($loc->id, $move->location->id);
        $this->assertSame($box->sn, $move->box_sn);
    }

    /** User can have permissions attached directly. */
    public function test_user_has_direct_permissions(): void
    {
        $user = User::factory()->create(['active' => true, 'phone' => '01099988777']);
        $perm = Permission::firstOrCreate(['id' => 'stock.view'], ['grp' => 't', 'label' => 'عرض المخزون']);
        $user->permissions()->attach($perm->id);
        $this->assertTrue($user->hasPermission('stock.view'));
        $this->assertFalse($user->hasPermission('stock.waste'));
    }

    /** User can have roles with permissions. */
    public function test_user_has_role_permissions(): void
    {
        $user = User::factory()->create(['active' => true, 'phone' => '01099988776']);
        $role = Role::firstOrCreate(['slug' => 'cashier'], ['name' => 'كاشير']);
        $role->permissions()->sync(['pos.sell', 'stock.view']);
        $user->roles()->attach($role->id);
        $this->assertTrue($user->hasPermission('pos.sell'));
        $this->assertTrue($user->hasPermission('stock.view'));
    }

    /** Location has type and active flag. */
    public function test_location_has_type_and_active(): void
    {
        $loc = Location::create(['id' => 'loc-test', 'name' => 'موقع اختبار', 'type' => 'shop', 'active' => true, 'sort' => 1]);
        $this->assertSame('shop', $loc->type);
        $this->assertTrue($loc->active);
        $this->assertSame('موقع اختبار', $loc->name);
    }

    /** Family can have parent and arm. */
    public function test_family_has_parent_and_arm(): void
    {
        $parent = Family::create(['name' => 'أم', 'arm' => 'rostos', 'tag' => '#A']);
        $child = Family::create(['name' => 'ابن', 'parent_id' => $parent->id, 'arm' => 'rostos']);
        $this->assertSame($parent->id, $child->parent->id);
        $this->assertSame('rostos', $child->arm);
        $this->assertSame($parent->id, $child->parent_id);
    }
}
