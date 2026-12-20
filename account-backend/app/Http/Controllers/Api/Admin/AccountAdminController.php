<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\CreditWallet;
use App\Models\LoginSession;
use App\Models\Organization;
use App\Models\OrgMember;
use App\Models\OrgMemberProduct;
use App\Models\User;
use App\Services\AccountSuspension;
use App\Services\AdminAudit;
use App\Services\AuthService;
use App\Services\LoginSessionService;
use App\Services\OrgService;
use Illuminate\Http\Request;

/**
 * Super admin → user / org detail data + account actions (.project/plans/admin-accounts.md).
 * Subscriptions, invoices and plan changes live in the billing specialist's endpoints
 * (admin/{users|orgs}/{id}/billing …). Every action returns the fresh detail payload and writes
 * its own audit entry (the request is marked `audited`, so AuditAdminWrites skips it).
 *
 *   GET  admin/users/{user}                         → {user, organizations, sessions, credits, audit}
 *   POST admin/users/{user}/suspend {reason}        → 422 cannot_suspend_self | cannot_suspend_super_admin | already_suspended
 *   POST admin/users/{user}/reactivate {reason?}    → 422 not_suspended
 *   POST admin/users/{user}/sign-out-all {reason?}  → 422 cannot_target_self
 *   POST admin/users/{user}/verification/resend     → 422 already_verified
 *   POST admin/users/{user}/verification/mark-verified → 422 already_verified
 *   GET  admin/orgs/{org}                           → {organization, members, seats, credits, audit}
 *   POST admin/orgs/{org}/suspend {reason}          → 422 already_suspended
 *   POST admin/orgs/{org}/reactivate {reason?}      → 422 not_suspended
 */
class AccountAdminController extends Controller
{
    private const SESSIONS_SHOWN = 20;

    private const AUDIT_SHOWN = 20;

    public function __construct(
        private readonly AccountSuspension $suspension,
        private readonly AdminAudit $audit,
        private readonly LoginSessionService $loginSessions,
        private readonly AuthService $auth,
        private readonly OrgService $orgs,
    ) {}

    // ── Users ────────────────────────────────────────────────────────────────

    public function showUser(User $user)
    {
        return response()->json($this->userPayload($user));
    }

    public function suspendUser(Request $request, User $user)
    {
        $reason = $this->reason($request, required: true);
        $this->refuse($request->user()->is($user), 'cannot_suspend_self', "You can't suspend your own account.");
        // Standard guard: a super admin is never suspended from the panel (another super admin
        // could lock everyone out); remove the super-admin role first (database / seeder for now).
        $this->refuse($user->is_super_admin, 'cannot_suspend_super_admin', "Super admins can't be suspended. Remove their super-admin role first.");
        $this->refuse($user->isSuspended(), 'already_suspended', 'This account is already suspended.');

        $before = $this->suspensionState($user);
        $this->suspension->suspendUser($user, $request->user(), $reason);

        return $this->done($request, 'user.suspend', $user, $before, $this->suspensionState($user->fresh()), $reason, fn () => $this->userPayload($user->fresh()));
    }

    public function reactivateUser(Request $request, User $user)
    {
        $reason = $this->reason($request);
        $this->refuse(! $user->isSuspended(), 'not_suspended', 'This account is not suspended.');

        $before = $this->suspensionState($user);
        $this->suspension->reactivateUser($user);

        return $this->done($request, 'user.reactivate', $user, $before, $this->suspensionState($user->fresh()), $reason, fn () => $this->userPayload($user->fresh()));
    }

    public function signOutAll(Request $request, User $user)
    {
        $reason = $this->reason($request);
        $this->refuse($request->user()->is($user), 'cannot_target_self', 'Use Log out, or change your password from your Profile.');

        $active = LoginSession::where('user_id', $user->id)->whereNull('revoked_at')->count();
        $this->loginSessions->revokeAll($user, LoginSession::ADMIN_SIGN_OUT);
        $user->tokens()->delete();

        return $this->done($request, 'user.sign_out_all', $user, ['active_sessions' => $active], ['active_sessions' => 0], $reason, fn () => $this->userPayload($user->fresh()));
    }

    public function resendVerification(Request $request, User $user)
    {
        $this->refuse($user->email_verified_at !== null, 'already_verified', 'This email address is already verified.');
        $this->auth->sendVerificationEmail($user);

        return $this->done($request, 'user.verification_resend', $user, null, ['email' => $user->email], $this->reason($request), fn () => $this->userPayload($user));
    }

    public function markVerified(Request $request, User $user)
    {
        $this->refuse($user->email_verified_at !== null, 'already_verified', 'This email address is already verified.');
        $user->forceFill(['email_verified_at' => now()])->save();

        return $this->done($request, 'user.mark_verified', $user, ['email_verified_at' => null], ['email_verified_at' => $user->email_verified_at->toJSON()], $this->reason($request), fn () => $this->userPayload($user->fresh()));
    }

    // ── Orgs ─────────────────────────────────────────────────────────────────

    public function showOrg(Organization $org)
    {
        return response()->json($this->orgPayload($org));
    }

    public function suspendOrg(Request $request, Organization $org)
    {
        $reason = $this->reason($request, required: true);
        $this->refuse($org->isSuspended(), 'already_suspended', 'This organization is already suspended.');

        $before = $this->suspensionState($org);
        $this->suspension->suspendOrg($org, $request->user(), $reason);

        return $this->done($request, 'organization.suspend', $org, $before, $this->suspensionState($org->fresh()), $reason, fn () => $this->orgPayload($org->fresh()));
    }

    public function reactivateOrg(Request $request, Organization $org)
    {
        $reason = $this->reason($request);
        $this->refuse(! $org->isSuspended(), 'not_suspended', 'This organization is not suspended.');

        $before = $this->suspensionState($org);
        $this->suspension->reactivateOrg($org);

        return $this->done($request, 'organization.reactivate', $org, $before, $this->suspensionState($org->fresh()), $reason, fn () => $this->orgPayload($org->fresh()));
    }

    // ── Payloads ─────────────────────────────────────────────────────────────

    private function userPayload(User $user): array
    {
        $memberships = OrgMember::with('organization:id,name,slug,suspended_at')->where('user_id', $user->id)->get();

        return [
            'user' => [
                ...$user->only(['id', 'name', 'email', 'avatar_url', 'timezone', 'label', 'is_super_admin']),
                'email_verified_at' => $user->email_verified_at?->toJSON(),
                'created_at' => $user->created_at?->toJSON(),
                ...$this->suspension($user),
            ],
            'organizations' => $memberships->filter(fn ($m) => $m->organization)->map(fn (OrgMember $m) => [
                'id' => $m->org_id,
                'name' => $m->organization->name,
                'slug' => $m->organization->slug,
                'role' => $m->role,
                'suspended' => $m->organization->isSuspended(),
            ])->values(),
            'sessions' => LoginSession::where('user_id', $user->id)->orderByDesc('created_at')->orderByDesc('id')
                ->limit(self::SESSIONS_SHOWN)->get()->map(fn (LoginSession $s) => [
                    'id' => $s->id,
                    'user_agent' => $s->user_agent,
                    'ip' => $s->ip_address,
                    'created_at' => $s->created_at?->toJSON(),
                    'last_seen_at' => $s->last_seen_at?->toJSON(),
                    'revoked_at' => $s->revoked_at?->toJSON(),
                    'revoked_reason' => $s->revoked_reason,
                ]),
            'credits' => ['wallets' => $this->wallets(CreditWallet::with('org:id,name,slug')->where('user_id', $user->id))],
            'audit' => AuditAdminController::latestFor('user', $user->id, self::AUDIT_SHOWN),
        ];
    }

    private function orgPayload(Organization $org): array
    {
        $access = OrgMemberProduct::with('product:id,name,slug')->where('org_id', $org->id)->get()->groupBy('user_id');
        $members = OrgMember::with('user:id,name,email')->where('org_id', $org->id)->get();

        return [
            'organization' => [
                ...$org->toArray(),
                ...$this->suspension($org),
                'member_count' => $members->count(),
            ],
            'members' => $members->filter(fn ($m) => $m->user)->map(fn (OrgMember $m) => [
                'id' => $m->user_id,
                'name' => $m->user->name,
                'email' => $m->user->email,
                'role' => $m->role,
                'products' => ($access->get($m->user_id) ?? collect())->filter(fn ($a) => $a->product)->map(fn ($a) => [
                    'id' => $a->product_id, 'name' => $a->product->name,
                ])->values(),
            ])->values(),
            'seats' => $this->orgs->seatSummary($org),
            'credits' => ['wallets' => $this->wallets(CreditWallet::with('user:id,name,email')->where('org_id', $org->id))],
            'audit' => AuditAdminController::latestFor('organization', $org->id, self::AUDIT_SHOWN),
        ];
    }

    private function suspension(User|Organization $m): array
    {
        $by = $m->suspended_by ? User::find($m->suspended_by, ['id', 'email']) : null;

        return [
            'suspended_at' => $m->suspended_at?->toJSON(),
            'suspended_reason' => $m->suspended_reason,
            'suspended_by' => $m->suspended_by ? ['id' => $m->suspended_by, 'email' => $by?->email] : null,
        ];
    }

    private function wallets($query): array
    {
        return $query->orderBy('kind')->get()->map(fn (CreditWallet $w) => [
            'id' => $w->id, 'kind' => $w->kind, 'period' => $w->period,
            'included_balance' => $w->included_balance, 'purchased_balance' => $w->purchased_balance,
            'balance' => $w->total(), 'updated_at' => $w->updated_at?->toJSON(),
            'org' => $w->relationLoaded('org') && $w->org ? $w->org->only(['id', 'name', 'slug']) : null,
            'user' => $w->relationLoaded('user') && $w->user ? $w->user->only(['id', 'name', 'email']) : null,
        ])->all();
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function suspensionState(User|Organization $m): array
    {
        return ['suspended_at' => $m->suspended_at?->toJSON(), 'suspended_reason' => $m->suspended_reason, 'suspended_by' => $m->suspended_by];
    }

    private function reason(Request $request, bool $required = false): ?string
    {
        return $request->validate(['reason' => [$required ? 'required' : 'nullable', 'string', 'max:500']])['reason'] ?? null;
    }

    private function refuse(bool $condition, string $code, string $message): void
    {
        if ($condition) {
            abort(response()->json(['message' => $message, 'code' => $code], 422));
        }
    }

    private function done(Request $request, string $action, User|Organization $target, ?array $before, ?array $after, ?string $reason, callable $payload)
    {
        $this->audit->record($action, $target, $before, $after, $reason);
        $request->attributes->set('audited', true);

        return response()->json($payload());
    }
}
