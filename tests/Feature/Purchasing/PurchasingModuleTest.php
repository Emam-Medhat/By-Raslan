<?php

namespace Tests\Feature\Purchasing;

use App\Models\User;
use App\Modules\Catalog\Models\Item;
use App\Modules\Identity\Database\Seeders\IdentitySeeder;
use App\Modules\Identity\Models\Permission;
use App\Modules\Organization\Database\Seeders\OrganizationSeeder;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchasingModuleTest extends TestCase
{
    use RefreshDatabase;
    protected function setUp(): void { parent::setUp(); $this->seed(IdentitySeeder::class); $this->seed(OrganizationSeeder::class); }
    private function owner(): User { return User::where('is_owner', true)->firstOrFail(); }
    private function makeUser(array $perms = []): User {
        $u = User::create(['name'=>'U'.uniqid(),'phone'=>'01'.random_int(100000000,999999999),'password'=>'password123','active'=>true]);
        foreach ($perms as $p) { Permission::firstOrCreate(['id'=>$p],['grp'=>'t','label'=>$p]); $u->permissions()->attach($p,['granted_by'=>$this->owner()->id]); }
        return $u->fresh();
    }

    public function test_purchasing_pages_require_auth_and_permissions(): void
    {
        $this->get('/purchasing')->assertRedirect('/login');
        $user = $this->makeUser([]);
        $this->actingAs($user)->get('/purchasing')->assertForbidden();
        $viewer = $this->makeUser(['stock.view','nav.purchasing','nav.suppliers']);
        $this->actingAs($viewer)->get('/purchasing')->assertOk();
        $this->actingAs($viewer)->get('/purchasing/suppliers')->assertOk();
    }

    public function test_supplier_store_toggle_and_validation(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner)->post('/purchasing/suppliers', [])->assertSessionHasErrors(['name']);
        $this->actingAs($owner)->post('/purchasing/suppliers', ['name'=>'مورد أ','phone'=>'01099988777'])->assertRedirect();
        $s = Supplier::where('name','مورد أ')->firstOrFail();
        $this->assertDatabaseHas('suppliers',['id'=>$s->id,'active'=>true]);
        $this->actingAs($owner)->post('/purchasing/suppliers/'.$s->id.'/toggle')->assertRedirect();
        $this->assertFalse((bool)$s->fresh()->active);
    }

    public function test_po_store_validation_and_cancel(): void
    {
        $owner = $this->owner();
        $supplier = Supplier::create(['name'=>'س','active'=>true]);
        $item = Item::create(['name'=>'خام','kind'=>'raw','unit'=>'كجم','active'=>true]);
        $this->actingAs($owner)->post('/purchasing', [])->assertSessionHasErrors();

        $res = $this->actingAs($owner)->post('/purchasing', [
            'supplier_id'=>$supplier->id,
            'expected'=>now()->addDay()->format('Y-m-d'),
            'note'=>'n',
            'lines'=>[ ['item_id'=>$item->id,'qty'=>5,'price'=>10] ],
        ]);
        $res->assertRedirect();
        $po = PurchaseOrder::latest('id')->firstOrFail();
        $this->assertSame('open', $po->status);
        $this->assertDatabaseHas('po_lines',['po_id'=>$po->id,'item_id'=>$item->id]);
        $this->actingAs($owner)->post('/purchasing/'.$po->id.'/cancel')->assertRedirect();
        $this->assertSame('cancelled', $po->fresh()->status);
    }
}
