<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Named rate limiters for the auth and product routes (routes/api.php `throttle:<name>`).
 * Limits: config('security.rate_limits'). Over the limit → JSON 429
 * {message: "Too many attempts. Try again in N seconds.", code: too_many_attempts, retry_after}.
 */
class RateLimitServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $email = fn (Request $r) => mb_strtolower(trim((string) $r->input('email')));
        // A product is identified by its secret (verify-token has no `product` field).
        $product = fn (Request $r) => sha1((string) ($r->header('X-Product-Secret') ?: $r->ip()));

        RateLimiter::for('login', fn (Request $r) => [
            $this->limit('login', 'login:'.$email($r).'|'.$r->ip()),
            $this->limit('login_ip', 'login-ip:'.$r->ip()),
        ]);
        RateLimiter::for('forgot-password', fn (Request $r) => $this->limit('forgot_password', 'forgot:'.$email($r).'|'.$r->ip()));
        RateLimiter::for('reset-password', fn (Request $r) => $this->limit('reset_password', 'reset:'.$email($r).'|'.$r->ip()));
        RateLimiter::for('register', fn (Request $r) => $this->limit('register', 'register:'.$r->ip()));
        RateLimiter::for('verify-email', fn (Request $r) => $this->limit('verify_email', 'verify-email:'.$r->ip()));
        RateLimiter::for('handoff', fn (Request $r) => $this->limit('handoff', 'handoff:'.$r->ip()));
        RateLimiter::for('resend-verification', fn (Request $r) => $this->limit('resend_verification', 'resend:'.($r->user()?->getKey() ?? $r->ip())));
        RateLimiter::for('verify-token', fn (Request $r) => $this->limit('verify_token', 'verify-token:'.$product($r)));
        RateLimiter::for('product-api', fn (Request $r) => $this->limit('product', 'product:'.$product($r)));
    }

    private function limit(string $name, string $key): Limit
    {
        [$max, $minutes] = config("security.rate_limits.{$name}", [60, 1]);

        return Limit::perMinutes(max(1, (int) $minutes), max(1, (int) $max))->by($key)
            ->response(function (Request $request, array $headers) {
                $seconds = (int) ($headers['Retry-After'] ?? 60);

                return response()->json([
                    'message' => $seconds >= 120
                        ? 'Too many attempts. Try again in '.(int) ceil($seconds / 60).' minutes.'
                        : "Too many attempts. Try again in {$seconds} seconds.",
                    'code' => 'too_many_attempts',
                    'retry_after' => $seconds,
                ], 429, $headers);
            });
    }
}
