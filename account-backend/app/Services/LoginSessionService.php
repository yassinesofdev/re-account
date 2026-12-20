<?php

namespace App\Services;

use App\Models\LoginSession;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Login sessions (`sid`), .project/plans/single-session.md. A sign-in (login, register, password
 * reset) starts one and revokes the user's oldest active ones beyond `max_sessions_per_user`
 * (default 1: the previous device is signed out). The id lives in the RE-Account session under
 * SESSION_KEY and travels in the handoff JWT, so products can re-check it (product/session-status).
 */
class LoginSessionService
{
    public const SESSION_KEY = 'login_session_id';

    /** Revoked rows are kept this long (status lookups can still give a reason), then pruned. */
    private const KEEP_REVOKED_DAYS = 30;

    public function __construct(private readonly Settings $settings) {}

    /** Start a login session for this request's browser and remember it in the RE-Account session. */
    public function start(User $user, Request $request): LoginSession
    {
        $session = DB::transaction(function () use ($user, $request) {
            // Serialise sign-ins of one user, so two at once can't both survive.
            User::query()->whereKey($user->getKey())->lockForUpdate()->first();

            $new = LoginSession::create([
                'user_id' => $user->getKey(),
                'ip_address' => $request->ip(),
                'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
                'last_seen_at' => now(),
            ]);

            $keep = max(1, $this->maxSessions());
            $excess = LoginSession::query()
                ->where('user_id', $user->getKey())
                ->whereNull('revoked_at')
                ->whereKeyNot($new->getKey())
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->pluck('id')
                ->slice($keep - 1);

            if ($excess->isNotEmpty()) {
                LoginSession::query()->whereIn('id', $excess)
                    ->update(['revoked_at' => now(), 'revoked_reason' => LoginSession::REPLACED]);
            }

            return $new;
        });

        LoginSession::query()->whereNotNull('revoked_at')
            ->where('revoked_at', '<', now()->subDays(self::KEEP_REVOKED_DAYS))->delete();

        if ($request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, $session->getKey());
        }

        return $session;
    }

    public function find(?string $id): ?LoginSession
    {
        return is_string($id) && Str::isUuid($id) ? LoginSession::find($id) : null;
    }

    public function revoke(?string $id, string $reason): void
    {
        if (is_string($id) && Str::isUuid($id)) {
            LoginSession::query()->whereKey($id)->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'revoked_reason' => $reason]);
        }
    }

    /** Revoke every active login session of the user, except `$keep` (e.g. the current one). */
    public function revokeAll(User $user, string $reason, ?string $keep = null): void
    {
        LoginSession::query()->where('user_id', $user->getKey())->whereNull('revoked_at')
            ->when($keep, fn ($q) => $q->whereKeyNot($keep))
            ->update(['revoked_at' => now(), 'revoked_reason' => $reason]);
    }

    /**
     * Status for products: {active, reason, user_id}. reason: null (active), replaced, logout,
     * password_reset, password_changed, admin, admin_sign_out, suspended (the user), org_suspended
     * (only with `$orgId`: that org is suspended; not stored, ends when it's reactivated), or
     * unknown (no such sid / user deleted). Updates last_seen_at at most every 5 minutes.
     */
    public function status(?string $id, ?string $orgId = null): array
    {
        $session = $this->find($id);

        if (! $session) {
            return ['active' => false, 'reason' => 'unknown', 'user_id' => null];
        }

        if ($session->isActive() && $session->user?->isSuspended()) {
            return ['active' => false, 'reason' => LoginSession::SUSPENDED, 'user_id' => $session->user_id];
        }

        if ($session->isActive() && $orgId !== null && Organization::query()->whereKey(Str::isUuid($orgId) ? $orgId : null)->whereNotNull('suspended_at')->exists()) {
            return ['active' => false, 'reason' => 'org_suspended', 'user_id' => $session->user_id];
        }

        if ($session->isActive() && (! $session->last_seen_at || $session->last_seen_at->lt(now()->subMinutes(5)))) {
            $session->forceFill(['last_seen_at' => now()])->saveQuietly();
        }

        return [
            'active' => $session->isActive(),
            'reason' => $session->revoked_reason,
            'user_id' => $session->user_id,
        ];
    }

    public function maxSessions(): int
    {
        return (int) $this->settings->get('max_sessions_per_user');
    }
}
