<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\AuthenticatesProduct;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\User;
use App\Services\Credits\CreditException;
use App\Services\Credits\CreditRequests;
use App\Services\Credits\CreditService;
use App\Services\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Credits for products (X-Product-Secret). Post-paid (.project/plans/credits.md):
 *   GET  product/settings?product=                       → enforcement + rate limits
 *   GET  product/credits/balance?product=&user_id=&org_id= → can_ask + balance figures
 *   POST product/credits/usage {product, user_id, org_id?, meter, usage{}, idempotency_key, occurred_at?}
 *        → deducts (may go negative); repeats of a key deduct nothing (duplicate: true).
 * Errors: 401 bad secret · 422 {code: unknown_user | unknown_org | unknown_meter | meter_not_for_product}.
 */
class ProductCreditsController extends Controller
{
    use AuthenticatesProduct;

    public function __construct(private readonly CreditService $credits, private readonly Settings $settings) {}

    public function settings(Request $request)
    {
        $data = $request->validate(['product' => ['required', 'string']]);
        $this->product($request, $data['product']);

        return response()->json([
            'credits_enforced' => (bool) $this->settings->get('credits_enforced'),
            'ai_rate_per_minute' => (int) $this->settings->get('ai_rate_per_minute'),
            'ai_rate_per_day' => (int) $this->settings->get('ai_rate_per_day'),
            // Sign-in sessions: products cache session-status this long, and fail open this long.
            'session_check_seconds' => (int) $this->settings->get('session_check_seconds'),
            'session_fail_open_minutes' => (int) $this->settings->get('session_fail_open_minutes'),
            // Product session cookie length in days, sliding (Admin → Security).
            'session_days' => (int) $this->settings->get('product_session_days'),
        ]);
    }

    public function balance(Request $request)
    {
        $data = $request->validate([
            'product' => ['required', 'string'],
            'user_id' => ['required', 'string'],
            'org_id' => ['nullable', 'string'],
        ]);
        $this->product($request, $data['product']);
        [$user, $org] = $this->owner($data);

        return response()->json($this->credits->balance($user, $org));
    }

    public function usage(Request $request)
    {
        $data = $request->validate([
            'product' => ['required', 'string'],
            'user_id' => ['required', 'string'],
            'org_id' => ['nullable', 'string'],
            'meter' => ['required', 'string', 'max:100'],
            'usage' => ['required', 'array'],
            'usage.*' => ['nullable'],
            'idempotency_key' => ['required', 'string', 'max:191'],
            'occurred_at' => ['nullable', 'date'],
        ]);
        $product = $this->product($request, $data['product']);
        [$user, $org] = $this->owner($data);

        $result = $this->credits->recordUsage(
            $product, $user, $org, $data['meter'], $data['usage'], $data['idempotency_key'],
            isset($data['occurred_at']) ? Carbon::parse($data['occurred_at']) : null,
        );

        return response()->json($result, $result['duplicate'] ? 200 : 201);
    }

    /**
     * POST product/credits/request {product, user_id, org_id}: emails the org's owners and admins
     * (Figma's "request more"). 202 {sent}; 429 {code: rate_limited, retry_after}; 422 without an org.
     */
    public function request(Request $request, CreditRequests $requests)
    {
        $data = $request->validate([
            'product' => ['required', 'string'],
            'user_id' => ['required', 'string'],
            'org_id' => ['nullable', 'string'],
        ]);
        $this->product($request, $data['product']);
        [$user, $org] = $this->owner($data);
        if (! $org) {
            throw new CreditException('no_org', 'Only organization members can request credits; solo users top up.');
        }
        $result = $requests->request($user, $org);
        if ($result['sent'] === 0 && isset($result['retry_after'])) {
            return response()->json(['message' => 'Credits were already requested today.', 'code' => 'rate_limited', 'retry_after' => $result['retry_after']], 429);
        }

        return response()->json(['sent' => $result['sent']], 202);
    }

    /** @return array{0: User, 1: ?Organization} */
    private function owner(array $data): array
    {
        $user = Str::isUuid($data['user_id']) ? User::find($data['user_id']) : null;
        if (! $user) {
            throw new CreditException('unknown_user', 'Unknown user.');
        }
        $org = null;
        if (! empty($data['org_id'])) {
            $org = Str::isUuid($data['org_id']) ? Organization::find($data['org_id']) : null;
            if (! $org) {
                throw new CreditException('unknown_org', 'Unknown organization.');
            }
        }

        return [$user, $org];
    }
}
