<?php

/*
 * Sign-in security.
 * - `defaults`: super-admin settings (Admin → Security; App\Services\Settings, `settings` table;
 *   a saved row wins): single-session (.project/plans/single-session.md) and email verification.
 * - The rest is deploy-time config (env), read with config('security.…').
 */
return [
    'defaults' => [
        // A new sign-in signs out the user's oldest sessions beyond this many
        // (1 = one device at a time). Applies to super admins too.
        'max_sessions_per_user' => 1,

        // Products cache a "still signed in?" answer (product/session-status) this long, in seconds.
        'session_check_seconds' => 60,

        // While RE-Account can't be reached, products keep a session working this long (minutes)
        // after its last good answer, then sign it out (bounded fail-open).
        'session_fail_open_minutes' => 15,

        // Sign-in length, sliding (renewed while used): RE-Account's own web session (Sanctum
        // cookie) and the products' session cookies (Intelligence, Studio, Data Admin read it
        // from product/settings). Keep them aligned, or one ends before the other.
        'account_session_days' => 7,
        'product_session_days' => 7,

        // A verified email is needed to open a product (handoff) and to accept an org invite.
        // Super admins are exempt (staff accounts; they can't be locked out of the admin).
        'require_verified_email' => true,
    ],

    // Password reset links expire after this many minutes.
    'password_reset_minutes' => (int) env('PASSWORD_RESET_MINUTES', 60),

    /*
     * Rate limits (App\Providers\RateLimitServiceProvider): [max attempts, per N minutes].
     * Over the limit → JSON 429 {message, code: too_many_attempts, retry_after} + Retry-After.
     */
    'rate_limits' => [
        // Per email + IP, and per IP (many emails from one address).
        'login' => [(int) env('RATE_LOGIN', 5), 1],
        'login_ip' => [(int) env('RATE_LOGIN_IP', 30), 1],
        'forgot_password' => [(int) env('RATE_FORGOT_PASSWORD', 3), 15],
        'reset_password' => [(int) env('RATE_RESET_PASSWORD', 5), 15],
        // Per IP.
        'register' => [(int) env('RATE_REGISTER', 10), 60],
        'verify_email' => [(int) env('RATE_VERIFY_EMAIL', 10), 1],
        'handoff' => [(int) env('RATE_HANDOFF', 60), 1],
        // Per signed-in user.
        'resend_verification' => [(int) env('RATE_RESEND_VERIFICATION', 3), 10],
        // Per calling product (its secret), server to server.
        'verify_token' => [(int) env('RATE_VERIFY_TOKEN', 300), 1],
        'product' => [(int) env('RATE_PRODUCT_API', 6000), 1],
    ],
];
