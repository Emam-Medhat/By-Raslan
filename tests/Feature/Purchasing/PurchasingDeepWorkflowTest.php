<?php

namespace Tests\Feature\Purchasing;

use App\Models\User;
use App\Modules\Catalog\Models\Item;
use App\Modules\Identity\Database\Seeders\IdentitySeeder;
use App\Modules\Identity\Models\Permission;
use App\Modules\Inventory\Models\StockMove;
use App\Modules\Organization\Database\Seeders\OrganizationSeeder;
use App\Modules\Purchasing\Models\ItemSpecVersion;
use App\Modules\Purchasing\Models\OverrideRequest;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Models\Receipt;
use App\Modules\Purchasing\Models\ReceiptCheck;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Purchasing\Models\SupplierPayment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchasingDeepWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(IdentitySeeder::class);
        $this->seed(OrganizationSeeder::class);
    }

    private function owner(): User { return User::where('is_owner', true)->firstOrFail(); }

    private function makeUser(array $perms = []): User
    {
        $u = User::create(['name'=>'U'.uniqid(),'phone'=>'01'.random_int(100000000,999999999),'password'=>'password123','active'=>true]);
        foreach ($perms as $p) { Permission::firstOrCreate(['id'=>$p],['grp'=>'t','label'=>$p]); $u->permissions()->attach($p,['granted_by'=>$this->owner()->id]); }
        return $u->fresh();
    }

    public function test_supplier_create_update_toggle_validation_and_permissions(): void
    {
        $this->get('/purchasing/suppliers')->assertRedirect('/login');
        $noPerm = $this->makeUser([]);
        $this->actingAs($noPerm)->get('/purchasing/suppliers')->assertForbidden();

        $admin = $this->makeUser(['purchase.edit','stock.view','nav.suppliers']);
        $this->actingAs($admin)->get('/purchasing/suppliers')->assertOk();
        $this->actingAs($admin)->post('/purchasing/suppliers', [])->assertSessionHasErrors(['name']);
        $this->actingAs($admin)->post('/purchasing/suppliers', ['name'=>'مورد واحد','phone'=>'01099988777','terms'=>'اجل'])->assertRedirect();
        $supplier = Supplier::where('name','مورد واحد')->firstOrFail();
        $this->assertTrue((bool)$supplier->active);

        $this->actingAs($admin)->put('/purchasing/suppliers/'.$supplier->id, ['name'=>'مورد معدل','phone'=>'01199988777','terms'=>'كاش','active'=>1])->assertRedirect();
        $supplier->refresh();
        $this->assertSame('مورد معدل', $supplier->name);
        $this->assertSame('01199988777', $supplier->phone);

        $this->actingAs($admin)->post('/purchasing/suppliers/'.$supplier->id.'/toggle')->assertRedirect();
        $this->assertFalse((bool)$supplier->fresh()->active);
        $this->actingAs($admin)->post('/purchasing/suppliers/'.$supplier->id.'/toggle')->assertRedirect();
        $this->assertTrue((bool)$supplier->fresh()->active);

        $viewer = $this->makeUser(['stock.view','nav.suppliers']);
        $this->actingAs($viewer)->post('/purchasing/suppliers', ['name'=>'X'])->assertForbidden();
        $this->actingAs($viewer)->put('/purchasing/suppliers/'.$supplier->id, ['name'=>'Y'])->assertForbidden();
    }

    public function test_po_create_validation_cancel_and_invalid_transitions(): void
    {
        $owner = $this->owner();
        $supplier = Supplier::create(['name'=>'مورد','active'=>true]);
        $item = Item::create(['name'=>'خام','kind'=>'raw','unit'=>'كجم','active'=>true]);

        $this->actingAs($owner)->post('/purchasing', [])->assertSessionHasErrors();
        $this->actingAs($owner)->post('/purchasing', ['supplier_id'=>$supplier->id,'lines'=>[['item_id'=>$item->id,'qty'=>0,'price'=>1]]])->assertSessionHasErrors();

        $this->actingAs($owner)->post('/purchasing', [
            'supplier_id'=>$supplier->id,
            'expected'=>now()->addDay()->toDateString(),
            'note'=>'ملاحظة',
            'lines'=>[['item_id'=>$item->id,'qty'=>10,'price'=>5.5]],
        ])->assertRedirect();

        $po = PurchaseOrder::with('lines')->latest('id')->firstOrFail();
        $this->assertSame('open', $po->status);
        $this->assertCount(1, $po->lines);
        $this->assertSame(10.0, (float)$po->lines[0]->qty);
        $this->assertSame(0.0, (float)$po->lines[0]->received);

        $this->actingAs($owner)->get('/purchasing')->assertOk();
        $this->actingAs($owner)->get('/purchasing/create')->assertOk();
        $this->actingAs($owner)->get('/purchasing/'.$po->id)->assertOk()->assertSee('خام');

        $this->actingAs($owner)->post('/purchasing/'.$po->id.'/cancel')->assertRedirect();
        $this->assertSame('cancelled', $po->fresh()->status);
        $this->actingAs($owner)->post('/purchasing/'.$po->id.'/cancel')->assertSessionHasErrors('po');

        $this->actingAs($owner)->post('/purchasing/'.$po->id.'/receive', [
            'lines' => [1 => ['weighed'=>1,'rejected'=>0,'price'=>5.5]]
        ])->assertSessionHasErrors('receipt');
        $this->assertSame(0, StockMove::where('kind','receive')->count());
        $this->assertSame(0, Receipt::count());
    }

    public function test_partial_then_complete_receive_updates_stock_lot_and_blocks_done_po_rereceive(): void
    {
        $owner = $this->owner();
        $supplier = Supplier::create(['name'=>'مورد','active'=>true]);
        $item = Item::create(['name'=>'لحم','kind'=>'raw','unit'=>'كجم','active'=>true]);
        $po = PurchaseOrder::create(['no'=>500,'supplier_id'=>$supplier->id,'status'=>'open','created_by'=>$owner->id]);
        $po->lines()->create(['line'=>1,'item_id'=>$item->id,'qty'=>10,'price'=>100,'received'=>0]);
        ItemSpecVersion::create(['item_id'=>$item->id,'version'=>1,'snapshot'=>['checks'=>[['t'=>'نظافة']],'certs'=>[['n'=>'شهادة']],'temp_max'=>5,'min_shelf_days'=>2],'approved_by'=>$owner->id,'approved_at'=>now()]);

        $resp = $this->actingAs($owner)->post('/purchasing/'.$po->id.'/receive', [
            'invoice_no' => 'INV-1',
            'lines' => [1 => [
                'weighed'=>4,'rejected'=>0,'price'=>100,'temp'=>4,'expires'=>now()->addDays(5)->toDateString(),
                'checks'=>[['t'=>'نظافة','ok'=>true]],
                'docs'=>[['n'=>'شهادة','photo'=>'receipts/test.jpg']],
            ]]
        ]);
        $resp->assertSessionHasNoErrors();
        $resp->assertRedirect();

        $po->refresh(); $line = $po->lines()->firstOrFail();
        $this->assertSame('partial', $po->status);
        $this->assertSame(4.0, (float)$line->received);
        $receipt = Receipt::latest('id')->firstOrFail();
        $this->assertDatabaseHas('receipt_lines', ['receipt_id'=>$receipt->id,'item_id'=>$item->id,'accepted'=>4.000]);
        $this->assertDatabaseHas('lots', ['receipt_id'=>$receipt->id,'item_id'=>$item->id,'qty'=>4.000,'supplier_id'=>$supplier->id,'location_id'=>'main']);
        $this->assertSame(4.0, (float)StockMove::where('item_id',$item->id)->where('location_id','main')->sum('qty'));
        $this->assertSame(1, ReceiptCheck::where('receipt_id',$receipt->id)->count());

        $this->actingAs($owner)->post('/purchasing/'.$po->id.'/receive', [
            'invoice_no' => 'INV-2',
            'lines' => [1 => [
                'weighed'=>6,'rejected'=>0,'price'=>100,'temp'=>3,'expires'=>now()->addDays(5)->toDateString(),
                'checks'=>[['t'=>'نظافة','ok'=>true]],
                'docs'=>[['n'=>'شهادة','photo'=>'receipts/test.jpg']],
            ]]
        ])->assertRedirect();

        $po->refresh(); $line->refresh();
        $this->assertSame('done', $po->status);
        $this->assertSame(10.0, (float)$line->received);
        $this->assertSame(10.0, (float)StockMove::where('item_id',$item->id)->where('location_id','main')->sum('qty'));
        $this->assertSame(2, Receipt::count());

        $movesAfterDone = StockMove::count();
        $receiptsAfterDone = Receipt::count();
        $this->actingAs($owner)->post('/purchasing/'.$po->id.'/receive', [
            'lines' => [1 => ['weighed'=>1,'rejected'=>0,'price'=>100,'temp'=>3,'expires'=>now()->addDays(5)->toDateString(),'checks'=>[['t'=>'نظافة','ok'=>true]],'docs'=>[['n'=>'شهادة','missing'=>true]]]]
        ])->assertSessionHasErrors('receipt');
        $this->assertSame($movesAfterDone, StockMove::count());
        $this->assertSame($receiptsAfterDone, Receipt::count());
        $this->assertSame(10.0, (float)StockMove::where('item_id',$item->id)->where('location_id','main')->sum('qty'));
    }

    public function test_violation_requires_override_then_approved_override_allows_receive(): void
    {
        $owner = $this->owner();
        $supplier = Supplier::create(['name'=>'مورد','active'=>true]);
        $item = Item::create(['name'=>'جبن','kind'=>'raw','unit'=>'كجم','active'=>true]);
        $po = PurchaseOrder::create(['no'=>700,'supplier_id'=>$supplier->id,'status'=>'open','created_by'=>$owner->id]);
        $po->lines()->create(['line'=>1,'item_id'=>$item->id,'qty'=>5,'price'=>50,'received'=>0]);
        ItemSpecVersion::create(['item_id'=>$item->id,'version'=>1,'snapshot'=>['checks'=>[['t'=>'نظافة']],'certs'=>[],'temp_max'=>4,'min_shelf_days'=>0],'approved_by'=>$owner->id,'approved_at'=>now()]);

        $movesBefore = StockMove::count();
        $receiptsBefore = Receipt::count();
        $this->actingAs($owner)->post('/purchasing/'.$po->id.'/receive', [
            'lines' => [1 => ['weighed'=>2,'rejected'=>0,'price'=>50,'temp'=>9,'expires'=>now()->addDays(3)->toDateString(),'checks'=>[['t'=>'نظافة','ok'=>true]],'docs'=>[]]]
        ])->assertSessionHasErrors('receipt')->assertSessionHas('override_violations');
        $this->assertSame($movesBefore, StockMove::count());
        $this->assertSame($receiptsBefore, Receipt::count());
        $this->assertSame(0.0, (float)$po->fresh()->lines()->first()->received);

        $this->actingAs($owner)->post('/purchasing/'.$po->id.'/request-override', [
            'violations' => ['الحرارة أعلى من المسموح'],
            'value' => 100,
            'reason' => 'مورد موثوق وحالة طارئة',
        ])->assertRedirect();
        $ov = OverrideRequest::latest('id')->firstOrFail();
        $this->assertSame('pending', $ov->status);

        $noPerm = $this->makeUser([]);
        $this->actingAs($noPerm)->post('/overrides/'.$ov->id.'/decide', ['approve'=>1])->assertForbidden();

        $approver = $this->makeUser(['override.recv']);
        $this->actingAs($approver)->post('/overrides/'.$ov->id.'/decide', ['approve'=>1,'note'=>'موافق'])->assertRedirect();
        $ov->refresh();
        $this->assertSame('approved', $ov->status);
        $this->assertSame($approver->id, $ov->decided_by);

        $this->actingAs($owner)->post('/purchasing/'.$po->id.'/receive', [
            'override_id' => $ov->id,
            'lines' => [1 => ['weighed'=>2,'rejected'=>0,'price'=>50,'temp'=>9,'expires'=>now()->addDays(3)->toDateString(),'checks'=>[['t'=>'نظافة','ok'=>true]],'docs'=>[]]]
        ])->assertRedirect();

        $receipt = Receipt::firstOrFail();
        $this->assertSame($ov->id, $receipt->override_id);
        $this->assertSame(2.0, (float)StockMove::where('item_id',$item->id)->where('location_id','main')->sum('qty'));
        $this->assertSame('used', $ov->fresh()->status);
    }

    public function test_supplier_payment_validation_permissions_and_balance_effect(): void
    {
        $owner = $this->owner();
        $supplier = Supplier::create(['name'=>'مورد مالي','active'=>true]);
        $item = Item::create(['name'=>'خام','kind'=>'raw','unit'=>'كجم','active'=>true]);
        $po = PurchaseOrder::create(['no'=>900,'supplier_id'=>$supplier->id,'status'=>'open','created_by'=>$owner->id]);
        $po->lines()->create(['line'=>1,'item_id'=>$item->id,'qty'=>2,'price'=>10,'received'=>0]);
        ItemSpecVersion::create(['item_id'=>$item->id,'version'=>1,'snapshot'=>['checks'=>[],'certs'=>[]],'approved_by'=>$owner->id,'approved_at'=>now()]);
        $this->actingAs($owner)->post('/purchasing/'.$po->id.'/receive', [
            'lines' => [1 => ['weighed'=>2,'rejected'=>0,'price'=>10,'checks'=>[],'docs'=>[]]]
        ])->assertRedirect();

        $noPerm = $this->makeUser(['stock.view']);
        $this->actingAs($noPerm)->post('/purchasing/suppliers/'.$supplier->id.'/pay', ['amount'=>5,'method'=>'cash'])->assertForbidden();

        $payer = $this->makeUser(['acc.pay','nav.suppliers','stock.view']);
        $this->actingAs($payer)->post('/purchasing/suppliers/'.$supplier->id.'/pay', ['amount'=>0,'method'=>'cash'])->assertSessionHasErrors();
        $this->actingAs($payer)->post('/purchasing/suppliers/'.$supplier->id.'/pay', ['amount'=>5,'method'=>'cash','note'=>'دفعة','ref'=>'REF-1'])->assertRedirect();
        $this->assertDatabaseHas('supplier_payments', ['supplier_id'=>$supplier->id,'amount'=>5.00,'method'=>'cash']);
        $this->assertSame(1, SupplierPayment::where('supplier_id',$supplier->id)->count());

        $this->actingAs($owner)->get('/purchasing/suppliers')->assertOk()->assertSee('مورد مالي');
    }

    public function test_receiving_rejects_over_receive_and_no_accepted_lines_without_side_effects(): void
    {
        $owner = $this->owner();
        $supplier = Supplier::create(['name'=>'مورد','active'=>true]);
        $item = Item::create(['name'=>'خام','kind'=>'raw','unit'=>'كجم','active'=>true]);
        $po = PurchaseOrder::create(['no'=>950,'supplier_id'=>$supplier->id,'status'=>'open','created_by'=>$owner->id]);
        $po->lines()->create(['line'=>1,'item_id'=>$item->id,'qty'=>5,'price'=>10,'received'=>0]);
        ItemSpecVersion::create(['item_id'=>$item->id,'version'=>1,'snapshot'=>['checks'=>[],'certs'=>[]],'approved_by'=>$owner->id,'approved_at'=>now()]);

        $movesBefore = StockMove::count();
        $this->actingAs($owner)->post('/purchasing/'.$po->id.'/receive', [
            'lines' => [1 => ['weighed'=>2,'rejected'=>3,'price'=>10,'checks'=>[],'docs'=>[]]]
        ])->assertSessionHasErrors('receipt');
        $this->assertSame($movesBefore, StockMove::count());
        $this->assertSame(0, Receipt::count());

        $this->actingAs($owner)->post('/purchasing/'.$po->id.'/receive', [
            'lines' => [1 => ['weighed'=>-1,'rejected'=>0,'price'=>10,'checks'=>[],'docs'=>[]]]
        ])->assertSessionHasErrors('receipt');
        $this->assertSame(0, Receipt::count());
        $this->assertSame(0.0, (float)StockMove::where('item_id',$item->id)->sum('qty'));
    }
}
