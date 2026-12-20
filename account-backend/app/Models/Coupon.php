<?php

namespace App\Models;

use App\Services\Coupons\CouponSync;
use App\Services\Settings;
use Illuminate\Database\Eloquent\Attributes\Appends;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A discount code (owner 2026-11-26). Our row is the master copy; Stripe holds a
 * Coupon (the discount) + a Promotion code (the customer-typed code), created by
 * App\Services\Coupons\CouponSync. Credit top-ups are discounted locally (no Stripe coupon).
 */
#[Fillable([
    'code', 'name', 'note', 'percent_off', 'amount_off_cents', 'currency', 'duration', 'duration_in_months',
    'scope', 'product_ids', 'plan_ids', 'applies_to', 'credit_packs', 'max_redemptions', 'expires_at', 'is_active', 'require_card',
])]
#[Appends(['times_redeemed', 'stripe_sync_status'])]
class Coupon extends Model
{
    use HasUuids;

    /** Same as the column defaults, so a new (unsaved/unreloaded) model syncs the right values. */
    protected $attributes = ['is_active' => true, 'require_card' => true, 'scope' => 'all', 'applies_to' => 'subscriptions'];

    public const DURATIONS = ['once', 'repeating', 'forever'];

    public const SCOPES = ['all', 'personal', 'organization'];

    public const APPLIES_TO = ['subscriptions', 'credits', 'both'];

    public function forSubscriptions(): bool
    {
        return $this->applies_to !== 'credits';
    }

    public function forCredits(): bool
    {
        return $this->applies_to !== 'subscriptions';
    }

    protected function casts(): array
    {
        return [
            'percent_off' => 'float',
            'amount_off_cents' => 'integer',
            'duration_in_months' => 'integer',
            'product_ids' => 'array',
            'plan_ids' => 'array',
            'credit_packs' => 'array',
            'max_redemptions' => 'integer',
            'expires_at' => 'datetime',
            'is_active' => 'boolean',
            'require_card' => 'boolean',
            'stripe_synced' => 'array',
            'stripe_synced_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Coupon $c) {
            $c->code = strtoupper(trim((string) $c->code));
            if ($c->currency) {
                $c->currency = strtolower($c->currency);
            }
        });
    }

    /** @return HasMany<CouponRedemption, $this> */
    public function redemptions(): HasMany
    {
        return $this->hasMany(CouponRedemption::class);
    }

    public static function findByCode(string $code): ?self
    {
        return self::where('code', strtoupper(trim($code)))->first();
    }

    /** Amount taken off $cents (before tax), never more than $cents. */
    public function discountOn(int $cents): int
    {
        if ($cents <= 0) {
            return 0;
        }
        if ($this->percent_off !== null) {
            return min($cents, (int) round($cents * $this->percent_off / 100));
        }

        return min($cents, (int) $this->amount_off_cents);
    }

    public function isFullDiscount(): bool
    {
        return $this->percent_off !== null && $this->percent_off >= 100;
    }

    /** "20% off" / "$15 off", plus duration. */
    public function describe(): string
    {
        $off = $this->percent_off !== null
            ? rtrim(rtrim(number_format($this->percent_off, 2), '0'), '.').'% off'
            : strtoupper((string) $this->currency).' '.number_format($this->amount_off_cents / 100, 2).' off';

        return $off.match ($this->duration) {
            'once' => ' the first payment',
            'repeating' => " for {$this->duration_in_months} months",
            default => ' forever',
        };
    }

    /** What decides the Stripe Coupon (immutable in Stripe: a change means a new Coupon). */
    public function stripeDiscountShape(?array $stripeProductIds): array
    {
        return [
            'percent_off' => $this->percent_off,
            'amount_off' => $this->percent_off === null ? $this->amount_off_cents : null,
            'currency' => $this->percent_off === null ? ($this->currency ?: app(Settings::class)->currency()) : null,
            'duration' => $this->duration,
            'duration_in_months' => $this->duration === 'repeating' ? $this->duration_in_months : null,
            'products' => $stripeProductIds,
        ];
    }

    /** What decides the Stripe Promotion code (immutable except `active`). */
    public function stripeCodeShape(): array
    {
        return [
            'code' => $this->code,
            'max_redemptions' => $this->max_redemptions,
            'expires_at' => $this->expires_at?->getTimestamp(),
        ];
    }

    protected function timesRedeemed(): Attribute
    {
        return Attribute::get(fn () => $this->redemptions()->count());
    }

    protected function stripeSyncStatus(): Attribute
    {
        return Attribute::get(fn () => app(CouponSync::class)->status($this));
    }
}
