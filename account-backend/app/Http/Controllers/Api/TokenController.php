<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureLoginSessionActive;
use App\Models\Organization;
use App\Models\Product;
use App\Models\User;
use App\Services\LoginSessionService;
use App\Services\OrgService;
use App\Services\TokenService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class TokenController extends Controller
{
    public function __construct(
        private readonly TokenService $tokens,
        private readonly OrgService $orgs,
        private readonly LoginSessionService $loginSessions,
    ) {}

    public function verify(Request $request)
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
        ]);

        $secret = $request->header('X-Product-Secret');
        abort_if(! $secret, 401, 'Missing X-Product-Secret header.');

        $payload = $this->tokens->decode($data['token']);
        abort_if(! $payload || ($payload['purpose'] ?? null) !== 'handoff', 401, 'Invalid or expired token.');

        $product = Product::where('slug', $payload['product'])->where('is_active', true)->first();
        abort_if(! $product, 401, 'Unknown or inactive product.');
        abort_if(! Hash::check($secret, $product->secret_key), 401, 'Invalid product secret.');

        // Single use: checked last so a bad secret can't burn someone's token.
        abort_if(! $this->tokens->consumeHandoffToken($payload), 401, 'Token already used.');

        // The sign-in it came from must still be active (single-session.md): a token minted just
        // before the account signed in on another device is refused, like a pre-sid token.
        // Also refuses a suspended user, or a suspended org in org context (admin-accounts.md).
        $status = $this->loginSessions->status($payload['sid'] ?? null, ($payload['context'] ?? null) === 'org' ? ($payload['org_id'] ?? null) : null);
        if (! $status['active'] || $status['user_id'] !== $payload['user_id']) {
            return EnsureLoginSessionActive::revokedResponse($status['active'] ? 'unknown' : $status['reason']);
        }

        $subscribable = $payload['context'] === 'org'
            ? Organization::find($payload['org_id'] ?? null)
            : User::find($payload['user_id']);

        // Only an entitled subscription (active, trialing, past_due) grants a plan.
        $subscription = $subscribable?->subscriptionFor($product)?->load('plan');
        $plan = $subscription?->isEntitled() ? $subscription->plan : null;

        $user = User::find($payload['user_id']);
        $org = $subscribable instanceof Organization ? $subscribable : null;

        return response()->json([
            'user_id' => $payload['user_id'],
            // The login session: products store it and re-check it (product/session-status).
            'login_session_id' => $payload['sid'],
            'name' => $payload['name'],
            'email' => $payload['email'],
            'timezone' => $user?->timezone ?? 'UTC',
            // Additive (restructure contract): live, not from the JWT.
            'is_super_admin' => (bool) $user?->is_super_admin,
            'context' => $payload['context'],
            'org_id' => $payload['org_id'] ?? null,
            'org_name' => $payload['org_name'] ?? null,
            'org_role' => $payload['org_role'] ?? null,
            // Additive: org branding/defaults for products (null in personal context).
            'org' => $org?->productProfile(),
            'product' => $payload['product'],
            'plan' => $plan ? [
                'slug' => $plan->slug,
                'name' => $plan->name,
                // Org plans are per seat: the purchased quantity is the limit.
                'seat_limit' => $subscription->seatLimit(),
                'quantity' => $subscription->quantity,
                // Org plans: the "from" price (total at min seats); personal: the price.
                'price_cents' => $plan->price_cents,
                'billing_period' => $plan->billing_period,
                // Additive (seat bands): what this subscription costs per period, and the bands.
                'recurring_amount_cents' => $plan->isPerSeat() ? $plan->totalFor((int) ($subscription->quantity ?? $plan->minSeats())) : $plan->price_cents,
                'price_bands' => $plan->isPerSeat() ? $plan->bands() : null,
                'currency' => $plan->currency,
                'status' => $subscription->status,
                'current_period_end' => $subscription->current_period_end?->toJSON(),
            ] : null,
        ]);
    }
}
