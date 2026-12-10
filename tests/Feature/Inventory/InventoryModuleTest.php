<?php

namespace Tests\Feature\Inventory;

use App\Models\User;
use App\Modules\Catalog\Models\Item;
use App\Modules\Identity\Database\Seeders\IdentitySeeder;
use App\Modules\Identity\Models\Permission;
use App\Modules\Inventory\Models\Box;
use App\Modules\Inventory\Models\StockMove;
use App\Modules\Organization\Database\Seeders\OrganizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryModuleTest extends TestCase
{
    use RefreshDatabase;
    protected function setUp(): void { parent::setUp(); $this->seed(IdentitySeeder::class); $this->seed(OrganizationSeeder::class); }
    private function owner(): User { return User::where('is_owner', true)->firstOrFail(); }
    private function makeUser(array $perms = []): User {
        $u = User::create(['name'=>'U'.uniqid(),'phone'=>'01'.random_int(100000000,999999999),'password'=>'password123','active'=>true]);
        foreach ($perms as $p) { Permission::firstOrCreate(['id'=>$p],['grp'=>'t','label'=>$p]); $u->permissions()->attach($p,['granted_by'=>$this->owner()->id]); }
        return $u->fresh();
    }

    public function test_stock_pages_require_auth_and_permission(): void
    {
        $this->get('/stock')->assertRedirect('/login');
        $user = $this->makeUser([]);
        $this->actingAs($user)->get('/stock')->assertForbidden();
        $viewer = $this->makeUser(['stock.view','nav.stock','nav.dispose']);
        $this->actingAs($viewer)->get('/stock')->assertOk();
        $this->actingAs($viewer)->get('/stock/dispose')->assertOk();
        $this->actingAs($viewer)->get('/stock/export')->assertOk();
    }

    public function test_adjust_validation_and_box_resolve_missing(): void
    {
        $owner = $this->owner();
        $item = Item::create(['name'=>'صنف','kind'=>'product','unit'=>'كجم','active'=>true]);
        $this->actingAs($owner)->post('/stock/adjust', [])->assertSessionHasErrors(['item_id','location_id','qty']);

        $box = Box::create(['uid'=>'BX-1','item_id'=>$item->id,'location_id'=>'main','weight'=>2,'status'=>'ok']);
        StockMove::create(['item_id'=>$item->id,'location_id'=>'main','qty'=>1,'box_sn'=>$box->sn,'kind'=>'adjust','note'=>'missing']);

        $this->actingAs($this->makeUser(['stock.view']))->post('/boxes/resolve-missing', ['sn'=>$box->sn,'found'=>1])->assertForbidden();
        $admin = $this->makeUser(['stock.adjust','stock.view']);
        $this->actingAs($admin)->post('/boxes/resolve-missing', ['sn'=>$box->sn,'found'=>1])->assertRedirect();
    }
}
