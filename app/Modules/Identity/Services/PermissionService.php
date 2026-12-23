<?php

namespace App\Modules\Identity\Services;

use App\Models\User;
use App\Modules\Identity\Models\Permission;
use App\Shared\Support\Result;

/**
 * Central authorization brain for the Identity & Access module.
 *
 * Mirrors the legacy `has_perm` / `perm_limit` / `secure_grant` semantics:
 *  - owner bypasses everything
 *  - a permission can be time-bound (until) and amount-bound (max_amount)
 *  - granting is anti-escalation: you cannot grant a permission you do not
 *    hold, and you cannot grant the dangerous `users.manage` permission
 *    unless you already hold it.
 */
class PermissionService
{
    public function can(User $user, string $permission): bool
    {
        return $user->hasPermission($permission);
    }

    public function limit(User $user, string $permission): ?float
    {
        return $user->permissionLimit($permission);
    }

    /** @return list<string> */
    public function effective(User $user): array
    {
        if ($user->isOwner()) {
            return Permission::query()->pluck('id')->all();
        }

        return $user->effectivePermissions()->all();
    }

    /**
     * Grant a permission directly to a user, enforcing anti-escalation.
     *
     * Rules (mirrors legacy secure_grant()):
     *  - actor must hold `users.manage` (owner bypasses).
     *  - actor cannot grant to themself.
     *  - actor cannot modify the owner's grants.
     *  - actor cannot grant `users.manage` to anyone (owner-only).
     *  - actor cannot grant a permission they don't hold (delegation ceiling).
     *  - actor cannot grant a max_amount above their own limit for that permission.
     *  - the permission must exist in the catalog and the target must exist.
     */
    public function grant(User $actor, User $user, string $permission, ?string $until = null, ?float $maxAmount = null): Result
    {
        if (! $this->can($actor, 'users.manage')) {
            return Result::fail('لا تملك صلاحية إدارة المستخدمين');
        }

        // Cannot grant to yourself.
        if ($actor->id === $user->id) {
            return Result::fail('لا يمكنك منح صلاحية لنفسك');
        }

        // Cannot modify the owner's grants (owner already holds every permission).
        if ($user->isOwner()) {
            return Result::fail('ممنوع تعدل صلاحيات المالك — عنده كل الصلاحيات تلقائياً');
        }

        // Anti-escalation: cannot grant what you don't have (except owner).
        if (! $actor->isOwner() && ! $this->can($actor, $permission)) {
            return Result::fail('لا يمكنك منح صلاحية لا تملكها');
        }

        // Cannot grant `users.manage` to anyone — owner-only, and even owner is blocked
        // to prevent privilege escalation (mirrors secure_grant() lines 70-72).
        if ($permission === 'users.manage') {
            return Result::fail('ممنوع تمنح صلاحية إدارة المستخدمين — ده مقصور على المالك');
        }

        // The permission must exist in the catalog.
        if (! Permission::where('id', $permission)->exists()) {
            return Result::fail('الصلاحية مش موجودة في الكتالوج');
        }

        // Max-amount ceiling: you cannot grant a limit above your own limit.
        if (! $actor->isOwner() && $maxAmount !== null) {
            $actorLimit = $actor->permissionLimit($permission);
            if ($actorLimit !== null && $maxAmount > $actorLimit) {
                return Result::fail('المبلغ المحدد أكبر من حدك في هذه الصلاحية');
            }
        }

        $user->permissions()->syncWithoutDetaching([
            $permission => ['until' => $until, 'max_amount' => $maxAmount, 'granted_by' => $actor->id],
        ]);

        return Result::success();
    }

    public function revoke(User $actor, User $user, string $permission): Result
    {
        if (! $this->can($actor, 'users.manage')) {
            return Result::fail('لا تملك صلاحية إدارة المستخدمين');
        }

        $user->permissions()->detach($permission);

        return Result::success();
    }
}