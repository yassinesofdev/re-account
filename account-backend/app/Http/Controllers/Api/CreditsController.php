<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesOrganization;
use App\Http\Controllers\Controller;
use App\Services\AdminAudit;
use App\Models\OrgMember;
use App\Services\Credits\CreditService;
use App\Services\Credits\CreditTopUps;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Stripe\Exception\InvalidRequestException;

/**
 * Credits for signed-in people:
 *   GET orgs/{slug}/credits: owners/admins get the full overview (view: manager); members get
 *       only their own numbers (view: member): balance, limit, used, own analytics and usage rows.
 *   GET profile/credits: the solo (personal) wallet with analytics, alert settings and history.
 *   PUT profile/credits/settings {alert_thresholds: int[]|null}: a solo user's own alerts.
 */
class CreditsController extends Controller
{
    use ResolvesOrganization;

    public function __construct(private readonly CreditService $credits) {}

    public function org(Request $request, string $slug)
    {
        $org = $this->resolveOrg($request, $slug, 'view');

        if (Gate::forUser($request->user())->allows('update', $org)) {
            return response()->json($this->credits->orgOverview($org));
        }

        return response()->json($this->credits->memberOverview($org, $request->user()));
    }

    public function profile(Request $request)
    {
        return response()->json($this->credits->personalOverview($request->user()));
    }

    public function updateProfileSettings(Request $request)
    {
        $data = $request->validate([
            'alert_thresholds' => ['present', 'nullable', 'array', 'max:10'],
            'alert_thresholds.*' => ['integer', 'min:1', 'max:100'],
        ]);

        return response()->json(['settings' => $this->credits->updateUserSettings($request->user(), $data['alert_thresholds'])]);
    }

    /**
     * PUT orgs/{slug}/credits/limits/{userId} {mode: default|unlimited|limit|none, amount?}:
     * owners/admins set a member's monthly pool limit.
     */
    public function setLimit(Request $request, string $slug, string $userId)
    {
        $org = $this->resolveOrg($request, $slug, 'update');
        abort_unless(OrgMember::where('org_id', $org->id)->where('user_id', $userId)->exists(), 404, 'Member not found.');
        $data = $request->validate([
            'mode' => ['required', 'in:default,unlimited,limit,none'],
            'amount' => ['required_if:mode,limit', 'nullable', 'numeric', 'min:0', 'max:100000000'],
        ]);
        $before = $this->credits->poolLimitFor($org, $userId);
        $this->credits->setPoolLimit($org, $userId, $data['mode'], isset($data['amount']) ? (float) $data['amount'] : null, $request->user()->id);
        $after = $this->credits->poolLimitFor($org, $userId);
        app(AdminAudit::class)->org('org.credit_limit_changed', $org,
            ['user_id' => $userId, 'limit' => $before['limit'], 'is_default' => $before['is_default']],
            ['user_id' => $userId, 'limit' => $after['limit'], 'is_default' => $after['is_default']]);

        return response()->json(['pool_limit' => $after]);
    }

    /**
     * PUT orgs/{slug}/credits/settings {member_limit?: number|null, alert_thresholds?: int[]|null}:
     * owners/admins set the org's default member limit (null = no limit) and its usage alerts
     * (null = back to the platform default, [] = no alerts).
     */
    public function updateSettings(Request $request, string $slug)
    {
        $org = $this->resolveOrg($request, $slug, 'update');
        $data = $request->validate([
            'member_limit' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000000'],
            'alert_thresholds' => ['sometimes', 'nullable', 'array', 'max:10'],
            'alert_thresholds.*' => ['integer', 'min:1', 'max:100'],
        ]);

        $before = $this->credits->orgSettings($org);
        $after = $this->credits->updateOrgSettings($org, $data, $request->user()->id);
        app(AdminAudit::class)->org('org.credit_settings_changed', $org, array_intersect_key($before, $data), array_intersect_key($after, $data));

        return response()->json(['settings' => $after]);
    }

    /** GET credits/packs → {currency, stripe_configured, packs: [{index, credits, discount_percent, amount_minor, full_amount_minor}]} */
    public function packs(CreditTopUps $topUps)
    {
        return response()->json($topUps->packs());
    }

    /** POST profile/credits/checkout {pack} → {checkout_url}: a solo user's own top-up. */
    public function profileCheckout(Request $request, CreditTopUps $topUps)
    {
        $data = $request->validate(['pack' => ['required', 'integer', 'min:0'], 'coupon_code' => ['nullable', 'string', 'max:64']]);

        return response()->json(['checkout_url' => $topUps->checkout($request->user(), $data['pack'], $request->user(), $data['coupon_code'] ?? null)]);
    }

    /** POST orgs/{slug}/credits/checkout {pack} → {checkout_url}: owners/admins top up the org pool. */
    public function orgCheckout(Request $request, string $slug, CreditTopUps $topUps)
    {
        $org = $this->resolveOrg($request, $slug, 'update');
        $data = $request->validate(['pack' => ['required', 'integer', 'min:0'], 'coupon_code' => ['nullable', 'string', 'max:64']]);

        $url = $topUps->checkout($org, $data['pack'], $request->user(), $data['coupon_code'] ?? null);
        app(AdminAudit::class)->org('org.credits_checkout_started', $org, null, ['pack' => $data['pack'], 'coupon' => $data['coupon_code'] ?? null]);

        return response()->json(['checkout_url' => $url]);
    }

    /**
     * GET credits/checkout-sessions/{id}: the return page confirms the top-up (credits it now if
     * the webhook hasn't yet; idempotent) → {status, paid, credited, credits}.
     */
    public function checkoutSession(Request $request, string $id, CreditTopUps $topUps)
    {
        try {
            $session = $topUps->retrieve($id);
        } catch (InvalidRequestException $e) {
            abort_if($e->getHttpStatus() === 404, 404, 'Checkout session not found.');
            throw $e;
        }
        $meta = $session->toArray()['metadata'] ?? [];
        abort_if(! CreditTopUps::isTopUp($session) || ($meta['initiated_by_user_id'] ?? null) !== $request->user()->id, 404, 'Checkout session not found.');

        return response()->json($topUps->apply($session));
    }
}
