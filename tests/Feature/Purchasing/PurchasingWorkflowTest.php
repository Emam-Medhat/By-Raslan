<?php

namespace Tests\Feature\Purchasing;

use App\Models\User;
use App\Modules\Catalog\Models\Item;
use App\Modules\Identity\Database\Seeders\IdentitySeeder;
use App\Modules\Organization\Database\Seeders\OrganizationSeeder;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchasingWorkflowTest extends TestCase
{
    use RefreshDatabase;
    protected function setUp(): void { parent::setUp(); $this->seed(IdentitySeeder::class); $this->seed(OrganizationSeeder::class); }
    private function owner(): User { return User::where('is_owner', true)->firstOrFail(); }

    public function test_supplier_payment_and_specs_pages(): void
    {
        $owner = $this->owner();
        $supplier = Supplier::create(['name'=>'مورد','active'=>true]);
        $this->actingAs($owner)->post('/purchasing/suppliers/'.$supplier->id.'/pay', [
            'amount'=>100,'method'=>'cash','note'=>'دفعة','ref'=>'REF-WF','override'=>'1',
        ])->assertRedirect();
        $this->assertDatabaseHas('supplier_payments',['supplier_id'=>$supplier->id,'amount'=>100.00]);

        $item = Item::create(['name'=>'خام','kind'=>'raw','unit'=>'كجم','active'=>true]);
        $this->actingAs($owner)->get('/purchasing/specs')->assertOk();
        $this->actingAs($owner)->get('/purchasing/specs/'.$item->id)->assertOk();
    }

    public function test_receive_page_renders_for_open_po(): void
    {
        $owner = $this->owner();
        $supplier = Supplier::create(['name'=>'مورد','active'=>true]);
        $item = Item::create(['name'=>'خام','kind'=>'raw','unit'=>'كجم','active'=>true]);
        $po = PurchaseOrder::create(['no'=>901,'supplier_id'=>$supplier->id,'status'=>'open','created_by'=>$owner->id]);
        $po->lines()->create(['line'=>1,'item_id'=>$item->id,'qty'=>10,'price'=>5,'received'=>0]);
        $this->actingAs($owner)->get('/purchasing/receive/'.$po->id)->assertOk();
        $this->actingAs($owner)->get('/purchasing/'.$po->id)->assertOk();
        $this->actingAs($owner)->get('/purchasing/receipts')->assertOk();
    }
}
