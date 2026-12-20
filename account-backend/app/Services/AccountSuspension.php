<?php

namespace App\Services;

use App\Models\LoginSession;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Suspend / reactivate users and orgs (.project/plans/admin-accounts.md).
 *  - User: can't sign in (login → 403 account_suspended); every login session is revoked
 *    (RE-Account and products end within the check interval), Sanctum tokens deleted; verify-token,
 *    product/session-status and product/user-status refuse them.
 *  - Org: members can't use products in that org's context (handoff, verify-token and
 *    session-status with org_id refuse; user-status reports inactive); personal context and
 *    billing are untouched.
 * Callers (admin endpoints) check the guards and write the audit entry.
 */
class AccountSuspension
{
    public function __construct(private readonly LoginSessionService $sessions) {}

    public function suspendUser(User $user, User $by, string $reason): void
    {
        DB::transaction(function () use ($user, $by, $reason) {
            $user->forceFill(['suspended_at' => now(), 'suspended_by' => $by->getKey(), 'suspended_reason' => $reason])->save();
            $this->sessions->revokeAll($user, LoginSession::SUSPENDED);
            $user->tokens()->delete();
        });
    }

    public function reactivateUser(User $user): void
    {
        $user->forceFill(['suspended_at' => null, 'suspended_by' => null, 'suspended_reason' => null])->save();
    }

    public function suspendOrg(Organization $org, User $by, string $reason): void
    {
        $org->forceFill(['suspended_at' => now(), 'suspended_by' => $by->getKey(), 'suspended_reason' => $reason])->save();
    }

    public function reactivateOrg(Organization $org): void
    {
        $org->forceFill(['suspended_at' => null, 'suspended_by' => null, 'suspended_reason' => null])->save();
    }
}
