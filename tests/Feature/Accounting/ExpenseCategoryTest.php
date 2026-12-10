<?php

namespace Tests\Feature\Accounting;

use App\Models\User;
use App\Modules\Accounting\Models\Expense;
use App\Modules\Accounting\Models\ExpenseCategory;
use App\Modules\Identity\Models\Permission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExpenseCategoryTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(bool $owner = false, array $perms = []): User
    {
        $user = User::factory()->create([
            'is_owner' => $owner,
            'active' => true,
            'phone' => '010'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
        ]);
        foreach ($perms as $p) {
            Permission::firstOrCreate(['id' => $p], ['grp' => 'test', 'label' => $p]);
            $user->permissions()->attach($p);
        }
        return $user;
    }

    public function test_user_with_acc_approve_can_create_update_and_delete_unused_category(): void
    {
        $user = $this->makeUser(false, ['acc.approve']);

        $this->actingAs($user)
            ->post(route('expenses.categories.store'), ['name' => 'كهرباء'])
            ->assertRedirect();

        $cat = ExpenseCategory::where('name', 'كهرباء')->first();
        $this->assertNotNull($cat);
        $this->assertTrue((bool) $cat->active);

        $this->actingAs($user)
            ->put(route('expenses.categories.update', $cat), ['name' => 'كهرباء ومياه'])
            ->assertRedirect();
        $this->assertSame('كهرباء ومياه', $cat->fresh()->name);

        $this->actingAs($user)
            ->delete(route('expenses.categories.destroy', $cat))
            ->assertRedirect();
        $this->assertDatabaseMissing('expense_categories', ['id' => $cat->id]);
    }

    public function test_used_category_is_deactivated_not_deleted(): void
    {
        $user = $this->makeUser(false, ['acc.approve']);
        $cat = ExpenseCategory::create(['name' => 'إيجار-اختبار', 'active' => true]);
        $locationId = \Illuminate\Support\Facades\DB::table('locations')->value('id');
        if (! $locationId) {
            $locationId = 'loc-test';
            \Illuminate\Support\Facades\DB::table('locations')->insert([
                'id' => $locationId, 'name' => 'Test', 'type' => 'dark', 'active' => true, 'sort' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        // Link category to an expense so deletion would break history.
        $expense = Expense::create([
            'no' => 1,
            'day' => now()->toDateString(),
            'location_id' => $locationId,
            'category_id' => $cat->id,
            'amount' => 10,
            'paid_from' => 'cash',
            'status' => 'ok',
            'by' => $user->id,
            'at' => now(),
        ]);
        $this->assertNotNull($expense->id);

        $this->actingAs($user)
            ->delete(route('expenses.categories.destroy', $cat))
            ->assertRedirect();

        $cat->refresh();
        $this->assertDatabaseHas('expense_categories', ['id' => $cat->id, 'active' => false]);
    }

    public function test_user_without_acc_approve_cannot_manage_categories(): void
    {
        $user = $this->makeUser(false, ['acc.post']);
        $this->actingAs($user)
            ->post(route('expenses.categories.store'), ['name' => 'ممنوع'])
            ->assertForbidden();
        $this->assertDatabaseMissing('expense_categories', ['name' => 'ممنوع']);
    }
}
