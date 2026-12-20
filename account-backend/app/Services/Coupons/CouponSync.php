<?php

namespace App\Services\Coupons;

use App\Models\Coupon;
use App\Models\Plan;
use App\Services\Billing\BillingService;
use App\Services\Billing\StripeGateway;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\ApiErrorException;

/**
 * Pushes a coupon to Stripe: a Coupon (the discount) + a Promotion code (what
 * customers type). Same status pattern as plans: not_required (credits-only) ·
 * not_synced · out_of_sync · synced, against the `stripe_synced` snapshot.
 *
 * Stripe can't change a Coupon's discount (only name/metadata) nor a Promotion
 * code's code/limits (only active/metadata). So: discount or "applies to"
 * change → new Coupon + Promotion code, old Coupon deleted (customers who have
 * it keep it) and old code deactivated; code/expiry/max change → new Promotion
 * code only; name → updated in place; active → the code's `active` in place.
 */
class CouponSync
{
    public const NOT_REQUIRED = 'not_required';

    public const NOT_SYNCED = 'not_synced';

    public const OUT_OF_SYNC = 'out_of_sync';

    public const SYNCED = 'synced';

    public function __construct(
        private readonly StripeGateway $stripe,
        private readonly BillingService $billing,
    ) {}

    public function status(Coupon $coupon): string
    {
        if (! $coupon->forSubscriptions()) {
            return self::NOT_REQUIRED;
        }
        if (! $coupon->stripe_coupon_id || ! $coupon->stripe_promotion_code_id) {
            return self::NOT_SYNCED;
        }

        return $coupon->stripe_synced == $this->snapshot($coupon) ? self::SYNCED : self::OUT_OF_SYNC;
    }

    public function sync(Coupon $coupon): Coupon
    {
        $status = $this->status($coupon);
        if ($status === self::NOT_REQUIRED || $status === self::SYNCED) {
            return $coupon;
        }

        $this->billing->assertAvailable();
        $want = $this->snapshot($coupon);
        $had = (array) ($coupon->stripe_synced ?? []);
        $oldCoupon = $coupon->stripe_coupon_id;
        $oldCode = $coupon->stripe_promotion_code_id;

        $newCoupon = ! $oldCoupon || ($had['discount'] ?? null) != $want['discount'];
        $newCode = $newCoupon || ! $oldCode || ($had['code'] ?? null) != $want['code'];

        if ($newCoupon) {
            $d = $want['discount'];
            $coupon->stripe_coupon_id = $this->stripe->createCoupon(array_filter([
                'name' => $coupon->name,
                'percent_off' => $d['percent_off'],
                'amount_off' => $d['amount_off'],
                'currency' => $d['currency'],
                'duration' => $d['duration'],
                'duration_in_months' => $d['duration_in_months'],
                'applies_to' => $d['products'] ? ['products' => $d['products']] : null,
                'metadata' => ['coupon_id' => $coupon->id],
            ], fn ($v) => $v !== null));
        } elseif (($had['name'] ?? null) !== $want['name']) {
            $this->stripe->updateCoupon($coupon->stripe_coupon_id, ['name' => $coupon->name]);
        }

        if ($newCode) {
            // Stripe allows one active promotion code per code string: retire the old one first.
            if ($oldCode) {
                $this->stripe->updatePromotionCode($oldCode, ['active' => false]);
            }
            $c = $want['code'];
            $coupon->stripe_promotion_code_id = $this->stripe->createPromotionCode(array_filter([
                'promotion' => ['type' => 'coupon', 'coupon' => $coupon->stripe_coupon_id],
                'code' => $c['code'],
                'max_redemptions' => $c['max_redemptions'],
                'expires_at' => $c['expires_at'],
                'active' => $want['active'],
                'metadata' => ['coupon_id' => $coupon->id],
            ], fn ($v) => $v !== null));
        } elseif (($had['active'] ?? null) !== $want['active']) {
            $this->stripe->updatePromotionCode($coupon->stripe_promotion_code_id, ['active' => $want['active']]);
        }

        $coupon->forceFill(['stripe_synced' => $want, 'stripe_synced_at' => now()])->save();

        // Clean up what was replaced (not fatal: ours already points at the new objects).
        $this->quietly(fn () => $newCoupon && $oldCoupon && $this->stripe->deleteCoupon($oldCoupon));

        return $coupon;
    }

    /** @return array<string, mixed> */
    public function snapshot(Coupon $coupon): array
    {
        return [
            'discount' => $coupon->stripeDiscountShape($this->stripeProductIds($coupon)),
            'code' => $coupon->stripeCodeShape(),
            'name' => $coupon->name,
            'active' => (bool) $coupon->is_active,
        ];
    }

    /**
     * Stripe Product ids the coupon is limited to (from its plans/products), or null for all.
     *
     * @return array<int, string>|null
     */
    private function stripeProductIds(Coupon $coupon): ?array
    {
        if (! $coupon->plan_ids && ! $coupon->product_ids) {
            return null;
        }

        $ids = Plan::query()
            ->when($coupon->plan_ids, fn ($q) => $q->whereIn('id', $coupon->plan_ids))
            ->when(! $coupon->plan_ids && $coupon->product_ids, fn ($q) => $q->whereIn('product_id', $coupon->product_ids))
            ->whereNotNull('stripe_product_id')
            ->pluck('stripe_product_id')->unique()->sort()->values()->all();

        return $ids ?: null;
    }

    private function quietly(callable $fn): void
    {
        try {
            $fn();
        } catch (ApiErrorException $e) {
            Log::warning('Could not clean up an old Stripe coupon object', ['error' => $e->getMessage()]);
        }
    }
}
