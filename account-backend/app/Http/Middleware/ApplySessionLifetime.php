<?php

namespace App\Http\Middleware;

use App\Services\Settings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * RE-Account's web session length comes from Admin → Security (`account_session_days`, default 7)
 * instead of SESSION_LIFETIME. Laravel sessions are sliding: every request re-issues the cookie
 * and refreshes the stored session, so it ends only after that many days without use.
 * Global and prepended, so it runs before StartSession reads the lifetime.
 */
class ApplySessionLifetime
{
    public function __construct(private readonly Settings $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $days = (int) $this->settings->get('account_session_days');
        } catch (Throwable) {
            $days = 0; // settings unreadable (e.g. database not migrated): keep SESSION_LIFETIME
        }
        if ($days > 0) {
            config(['session.lifetime' => $days * 24 * 60]);
        }

        return $next($request);
    }
}
