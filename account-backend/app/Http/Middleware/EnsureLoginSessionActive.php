<?php

namespace App\Http\Middleware;

use App\Models\LoginSession;
use App\Services\LoginSessionService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * RE-Account cookie sessions must belong to an active login session (`sid`). One that was
 * revoked (signed in on another device, logged out, password reset) — or that predates login
 * sessions — is logged out with a JSON 401:
 *   {code: "session_replaced"}                         another device signed in
 *   {code: "session_ended", reason: "logout|password_reset|password_changed|admin|unknown"}
 * Only cookie (session) logins are checked; Sanctum bearer tokens and test `actingAs` users
 * have no login session in the RE-Account session store.
 */
class EnsureLoginSessionActive
{
    public function __construct(private readonly LoginSessionService $sessions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('web');

        if (! $request->hasSession() || ! $request->session()->has($guard->getName())) {
            return $next($request);
        }

        $sid = $request->session()->get(LoginSessionService::SESSION_KEY);
        $status = $this->sessions->status($sid);

        if ($status['active'] && $status['user_id'] === $request->session()->get($guard->getName())) {
            return $next($request);
        }

        $guard->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return self::revokedResponse($status['reason'] ?? 'unknown');
    }

    public static function revokedResponse(?string $reason): Response
    {
        return $reason === LoginSession::REPLACED
            ? response()->json([
                'message' => 'You were signed out because your account was used on another device.',
                'code' => 'session_replaced',
            ], 401)
            : response()->json([
                'message' => 'Your session has ended. Please sign in again.',
                'code' => 'session_ended',
                'reason' => $reason ?? 'unknown',
            ], 401);
    }
}
