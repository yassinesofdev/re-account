<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\Settings;
use Illuminate\Http\Request;

/**
 * Super admin → Security: sign-in session settings (.project/plans/single-session.md).
 *   GET admin/security → {settings: {max_sessions_per_user, session_check_seconds, session_fail_open_minutes, require_verified_email, account_session_days, product_session_days}, defaults}
 *   PUT admin/security {any of those} → same shape (422 on invalid values)
 */
class SecurityAdminController extends Controller
{
    private const KEYS = ['max_sessions_per_user', 'session_check_seconds', 'session_fail_open_minutes', 'require_verified_email', 'account_session_days', 'product_session_days'];

    private const BOOLEANS = ['require_verified_email'];

    public function __construct(private readonly Settings $settings) {}

    public function show()
    {
        return response()->json($this->payload($this->settings->all()));
    }

    public function update(Request $request)
    {
        $all = $this->settings->update($request->only(self::KEYS), $request->user()?->id);

        return response()->json($this->payload($all));
    }

    private function payload(array $all): array
    {
        $keys = array_flip(self::KEYS);

        return [
            'settings' => collect(array_intersect_key($all, $keys))
                ->map(fn ($v, $k) => in_array($k, self::BOOLEANS, true) ? (bool) $v : (int) $v)->all(),
            'defaults' => array_intersect_key($this->settings->defaults(), $keys),
        ];
    }
}
