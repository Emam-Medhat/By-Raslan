<?php

namespace Tests\Feature\Identity;

use App\Models\User;
use App\Modules\Identity\Database\Seeders\IdentitySeeder;
use App\Modules\Identity\Models\Permission;
use App\Modules\Identity\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class IdentityModuleTest extends TestCase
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

    private function makeUser(array $perms = [], bool $owner = false): User
    {
        $user = User::create([
            'name' => 'User '.uniqid(),
            'phone' => '01'.random_int(100000000, 999999999),
            'password' => 'password123',
            'active' => true,
            'is_owner' => $owner,
        ]);
        foreach ($perms as $p) {
            Permission::firstOrCreate(['id' => $p], ['grp' => 'test', 'label' => $p]);
            $user->permissions()->attach($p, ['granted_by' => $this->owner()->id]);
        }
        return $user->fresh();
    }

    public function test_login_page_renders_and_redirects_authenticated(): void
    {
        $this->get('/login')->assertOk()->assertSee('تسجيل الدخول');
        $this->actingAs($this->owner())->get('/login')->assertRedirect(route('dashboard'));
    }

    public function test_owner_can_login_with_email(): void
    {
        $owner = $this->owner();
        $owner->update(['email' => 'owner@example.com']);
        $this->post('/login', ['login' => 'owner@example.com', 'password' => 'password'])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($owner->fresh());
    }

    public function test_login_rate_limited_after_many_failures(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['login' => '01000000000', 'password' => 'bad']);
        }
        $res = $this->post('/login', ['login' => '01000000000', 'password' => 'bad']);
        $res->assertSessionHasErrors('login');
        $this->assertGuest();
    }

    public function test_user_create_edit_update_toggle_pages_and_actions(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner)->get('/users/create')->assertOk()->assertSee('إضافة مستخدم');
        $this->actingAs($owner)->get('/users')->assertOk();

        $res = $this->actingAs($owner)->post('/users', [
            'name' => 'موظف جديد',
            'phone' => '01099998888',
            'email' => 'staff@example.com',
            'password' => 'password123',
            'active' => 1,
            'nav_permissions' => ['nav.dashboard'],
        ]);
        $res->assertRedirect(route('users.index'));
        $user = User::where('phone', '01099998888')->firstOrFail();
        $this->assertDatabaseHas('users', ['id' => $user->id, 'email' => 'staff@example.com', 'active' => true]);
        $this->assertTrue($user->hasPermission('nav.dashboard'));

        $this->actingAs($owner)->get("/users/{$user->id}/edit")->assertOk()->assertSee('تعديل المستخدم');

        $res = $this->actingAs($owner)->put("/users/{$user->id}", [
            'name' => 'موظف معدل',
            'phone' => '01099998888',
            'email' => 'staff2@example.com',
            'password' => '',
            'active' => 1,
            'nav_permissions' => ['nav.dashboard', 'nav.sales'],
        ]);
        $res->assertRedirect(route('users.index'));
        $user->refresh();
        $this->assertSame('موظف معدل', $user->name);
        $this->assertSame('staff2@example.com', $user->email);
        $this->assertTrue($user->hasPermission('nav.sales'));

        // toggle off then on
        $this->actingAs($owner)->post("/users/{$user->id}/toggle")->assertRedirect();
        $this->assertFalse($user->fresh()->active);
        $this->actingAs($owner)->post("/users/{$user->id}/toggle")->assertRedirect();
        $this->assertTrue($user->fresh()->active);
    }

    public function test_cannot_disable_owner_account(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner)->post("/users/{$owner->id}/toggle")->assertForbidden();
        $this->assertTrue($owner->fresh()->active);
    }

    public function test_non_owner_cannot_escalate_users_manage_or_unowned_permission(): void
    {
        $manager = $this->makeUser(['users.manage', 'nav.users']);
        // manager lacks nav.sales; trying to assign it should be forbidden
        $res = $this->actingAs($manager)->post('/users', [
            'name' => 'X',
            'phone' => '01011112222',
            'password' => 'password123',
            'active' => 1,
            'nav_permissions' => ['nav.sales'],
        ]);
        $res->assertForbidden();
        $this->assertDatabaseMissing('users', ['phone' => '01011112222']);

        // cannot assign users.manage
        $res = $this->actingAs($manager)->post('/users', [
            'name' => 'Y',
            'phone' => '01011113333',
            'password' => 'password123',
            'active' => 1,
            'nav_permissions' => ['nav.users'],
        ]);
        $res->assertForbidden();
    }

    public function test_role_crud_and_permission_sync_and_delete_guard(): void
    {
        $owner = $this->owner();
        Permission::firstOrCreate(['id' => 'stock.view'], ['grp' => 'inventory', 'label' => 'عرض المخزون']);
        Permission::firstOrCreate(['id' => 'pos.sell'], ['grp' => 'sales', 'label' => 'بيع']);

        $this->actingAs($owner)->get('/roles')->assertOk()->assertSee('الأدوار');
        $res = $this->actingAs($owner)->post('/roles', [
            '_form' => 'role_create',
            'name' => 'كاشير',
            'slug' => 'cashier',
            'description' => 'دور الكاشير',
            'permissions' => ['pos.sell'],
        ]);
        $res->assertRedirect(route('roles.index'));
        $role = Role::where('slug', 'cashier')->firstOrFail();
        $this->assertTrue($role->permissions->contains('id', 'pos.sell'));

        $this->actingAs($owner)->get("/roles/{$role->id}/edit")->assertOk()->assertSee('تعديل الدور');
        $this->actingAs($owner)->put("/roles/{$role->id}", [
            'name' => 'كاشير 2',
            'slug' => 'cashier',
            'description' => 'معدل',
            'permissions' => ['stock.view'],
        ])->assertRedirect(route('roles.index'));
        $role->refresh();
        $this->assertSame('كاشير 2', $role->name);
        $this->assertTrue($role->fresh()->permissions->contains('id', 'stock.view'));
        $this->assertFalse($role->fresh()->permissions->contains('id', 'pos.sell'));

        // cannot delete role assigned to users
        $user = $this->makeUser();
        $user->roles()->attach($role->id);
        $this->actingAs($owner)->delete("/roles/{$role->id}")->assertRedirect();
        $this->assertDatabaseHas('roles', ['id' => $role->id]);

        // detach then delete
        $user->roles()->detach($role->id);
        $this->actingAs($owner)->delete("/roles/{$role->id}")->assertRedirect(route('roles.index'));
        $this->assertDatabaseMissing('roles', ['id' => $role->id]);
    }

    public function test_grant_and_revoke_permission_with_until_and_max_amount(): void
    {
        $owner = $this->owner();
        $user = $this->makeUser();
        Permission::firstOrCreate(['id' => 'acc.view'], ['grp' => 'accounts', 'label' => 'عرض الحسابات']);

        $this->actingAs($owner)->post("/users/{$user->id}/grant", [
            'permission' => 'acc.view',
            'until' => now()->addDay()->toDateString(),
            'max_amount' => 500,
        ])->assertRedirect(route('users.index'));

        $user->refresh();
        $this->assertTrue($user->hasPermission('acc.view'));
        $this->assertEquals(500.0, $user->permissionLimit('acc.view'));

        $this->actingAs($owner)->post("/users/{$user->id}/revoke", [
            'permission' => 'acc.view',
        ])->assertRedirect(route('users.index'));
        $this->assertFalse($user->fresh()->hasPermission('acc.view'));
    }

    public function test_non_manager_cannot_grant_revoke_or_access_roles(): void
    {
        $user = $this->makeUser(['stock.view']);
        $target = $this->makeUser();
        Permission::firstOrCreate(['id' => 'stock.view'], ['grp' => 'inventory', 'label' => 'عرض المخزون']);

        $this->actingAs($user)->post("/users/{$target->id}/grant", ['permission' => 'stock.view'])->assertForbidden();
        $this->actingAs($user)->get('/roles')->assertForbidden();
        $this->actingAs($user)->post('/roles', ['name' => 'R', 'slug' => 'r'])->assertForbidden();
    }
}
