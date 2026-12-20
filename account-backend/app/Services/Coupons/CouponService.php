<?php

namespace App\Services\Coupons;

use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Checks a customer-typed code against our rules (the master copy) and records
 * redemptions. Stripe enforces its copy too (promotion code limits), but scope,
 * plans and credit packs are only ours.
 */
class CouponService
{
    /**
     * The coupon for $code if it may be used on $plan, else a 422 on `coupon_code`.
     */
    public function forPlan(string $code, Plan $plan): Coupon
    {
        $coupon = $this->usable($code);

        if (! $coupon->forSubscriptions()) {
            $this->fail('This code is for credit packs only, not for plans.');
        }
        if ($coupon->scope !== 'all' && $coupon->scope !== $plan->scope) {
            $this->fail($plan->scope === 'organization' ? 'This code is for personal plans only.' : 'This code is for organization plans only.');
        }
        if ($coupon->plan_ids && ! in_array($plan->id, $coupon->plan_ids, true)) {
            $this->fail("This code doesn't apply to {$plan->name}.");
        }
        if ($coupon->product_ids && ! in_array($plan->product_id, $coupon->product_ids, true)) {
            $this->fail("This code doesn't apply to {$plan->name}.");
        }
        if ($coupon->stripe_promotion_code_id === null || app(CouponSync::class)->status($coupon) !== CouponSync::SYNCED) {
            $this->fail('This code isn\'t ready yet. Please try again later.');
        }

        return $coupon;
    }

    /**
     * The coupon for $code if it may be used on a credit pack of $credits, else a 422.
     */
    public function forCredits(string $code, int $credits, Organization|User $owner): Coupon
    {
        $coupon = $this->usable($code);

        if (! $coupon->forCredits()) {
            $this->fail('This code is for plans only, not for credit packs.');
        }
        $scope = $owner instanceof Organization ? 'organization' : 'personal';
        if ($coupon->scope !== 'all' && $coupon->scope !== $scope) {
            $this->fail($scope === 'organization' ? 'This code is for personal purchases only.' : 'This code is for organizations only.');
        }
        if ($coupon->credit_packs && ! in_array($credits, array_map('intval', $coupon->credit_packs), true)) {
            $this->fail("This code doesn't apply to this credit pack.");
        }

        return $coupon;
    }

    /** First-period summary for the UI. @return array<string, mixed> */
    public function present(Coupon $coupon, ?int $beforeCents = null): array
    {
        $discount = $beforeCents !== null ? $coupon->discountOn($beforeCents) : null;

        return [
            'code' => $coupon->code,
            'name' => $coupon->name,
            'description' => $coupon->describe(),
            'percent_off' => $coupon->percent_off,
            'amount_off_cents' => $coupon->amount_off_cents,
            'duration' => $coupon->duration,
            'duration_in_months' => $coupon->duration_in_months,
            'discount_cents' => $discount,
        ];
    }

    public function record(Coupon $coupon, Organization|User $subject, string $source, array $extra = []): CouponRedemption
    {
        $attrs = [
            'coupon_id' => $coupon->id,
            'subscribable_type' => $subject::class,
            'subscribable_id' => $subject->id,
            'source' => $source,
            ...$extra,
        ];

        return isset($attrs['reference'])
            ? CouponRedemption::firstOrCreate(['reference' => $attrs['reference']], $attrs)
            : CouponRedemption::create($attrs);
    }

    private function usable(string $code): Coupon
    {
        $coupon = Coupon::findByCode($code);

        if (! $coupon || ! $coupon->is_active) {
            $this->fail('This code isn\'t valid.');
        }
        if ($coupon->expires_at && $coupon->expires_at->isPast()) {
            $this->fail('This code has expired.');
        }
        if ($coupon->max_redemptions !== null && $coupon->times_redeemed >= $coupon->max_redemptions) {
            $this->fail('This code has been used up.');
        }

        return $coupon;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['coupon_code' => $message]);
    }
}
