<?php

namespace Tests\Feature\Purchasing;

use App\Models\User;
use App\Modules\Identity\Models\Permission;
use App\Modules\Purchasing\Models\OverrideRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OverrideDecisionTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(array $perms = []): User
    {
        $user = User::factory()->create(['is_owner' => false, 'active' => true, 'phone' => '010'.str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT)]);
        foreach ($perms as $p) {
            Permission::firstOrCreate(['id' => $p], ['grp' => 'test', 'label' => $p]);
            $user->permissions()->attach($p);
        }
        return $user;
    }

    public function test_override_can_be_approved_and_rejected_with_permission(): void
    {
        $approver = $this->makeUser(['override.recv']);
        $ov = OverrideRequest::create([
            'kind' => 'recv',
            'ref' => 'PO-1',
            'violations' => ['temp high'],
            'value' => 100,
            'reason' => 'supplier issue',
            'status' => 'pending',
        ]);

        $res = $this->actingAs($approver)->post(route('overrides.decide', $ov), [
            'approve' => 1,
            'note' => 'ok',
        ]);
        $res->assertRedirect();
        $ov->refresh();
        $this->assertSame('approved', $ov->status);
        $this->assertSame($approver->id, $ov->decided_by);
        $this->assertSame('ok', $ov->decision_note);
        $this->assertNotNull($ov->decided_at);

        $ov2 = OverrideRequest::create([
            'kind' => 'recv', 'ref' => 'PO-2', 'violations' => ['x'], 'value' => 10, 'reason' => 'bad', 'status' => 'pending',
        ]);
        $this->actingAs($approver)->post(route('overrides.decide', $ov2), ['approve' => 0, 'note' => 'no'])->assertRedirect();
        $this->assertSame('rejected', $ov2->fresh()->status);
    }

    public function test_user_without_override_permission_cannot_decide(): void
    {
        $user = $this->makeUser([]); // no override.recv
        $ov = OverrideRequest::create([
            'kind' => 'recv', 'ref' => 'PO-3', 'violations' => ['x'], 'value' => 10, 'reason' => 'bad', 'status' => 'pending',
        ]);

        $this->actingAs($user)->post(route('overrides.decide', $ov), ['approve' => 1])->assertForbidden();
        $this->assertSame('pending', $ov->fresh()->status);
    }

    public function test_pending_only_decision_guard(): void
    {
        $approver = $this->makeUser(['override.recv']);
        $ov = OverrideRequest::create([
            'kind' => 'recv', 'ref' => 'PO-4', 'violations' => ['x'], 'value' => 10, 'reason' => 'bad', 'status' => 'approved',
        ]);
        $res = $this->actingAs($approver)->post(route('overrides.decide', $ov), ['approve' => 0, 'note' => 'late']);
        $res->assertRedirect();
        $res->assertSessionHasErrors('override');
        $this->assertSame('approved', $ov->fresh()->status);
    }
}
