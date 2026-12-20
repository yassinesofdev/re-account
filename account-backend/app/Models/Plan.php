<?php

namespace App\Models;

use App\Services\Billing\Vat;
use App\Services\Settings;
use App\Support\SeatPricing;
use Illuminate\Database\Eloquent\Attributes\Appends;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['product_id', 'name', 'slug', 'scope', 'price_cents', 'price_bands', 'min_seats', 'billing_period', 'is_active', 'stripe_price_id', 'stripe_product_id'])]
#[Appends(['is_purchasable', 'stripe_sync_status', 'max_seats', 'currency', 'vat'])]
class Plan extends Model
{
    use HasFactory, HasUuids;

    public const SYNC_NOT_REQUIRED = 'not_required';

    public const SYNC_NOT_SYNCED = 'not_synced';

    public const SYNC_OUT_OF_SYNC = 'out_of_sync';

    public const SYNC_SYNCED = 'synced';

    protected function casts(): array
    {
        return [
            'price_cents' => 'integer',
            'price_bands' => 'array',
            'min_seats' => 'integer',
            'is_active' => 'boolean',
            'stripe_synced_price_cents' => 'integer',
            'stripe_synced_price_bands' => 'array',
            'stripe_synced_at' => 'datetime',
        ];
    }

    public const DEFAULT_MIN_SEATS = 2;

    protected static function booted(): void
    {
        // Org plans are priced by graduated seat bands (.project/plans/seat-bands.md);
        // price_cents holds the derived "from" price = the total at min_seats.
        // A bare price_cents (legacy callers, factories) becomes one open band.
        static::saving(function (Plan $plan) {
            $plan->min_seats ??= self::DEFAULT_MIN_SEATS;

            if ($plan->scope !== 'organization') {
                $plan->price_bands = null;

                return;
            }

            if ($plan->price_bands === null || ($plan->isDirty('price_cents') && ! $plan->isDirty('price_bands'))) {
                $plan->price_bands = SeatPricing::single((int) $plan->price_cents);
            }

            $plan->price_bands = SeatPricing::normalize($plan->price_bands);
            $plan->price_cents = SeatPricing::total($plan->price_bands, $plan->min_seats);
        });
    }

    /**
     * The org plan's seat bands (personal plans: none).
     *
     * @return array<int, array{up_to: ?int, flat_cents: ?int, unit_cents: ?int}>
     */
    public function bands(): array
    {
        if (! $this->isPerSeat()) {
            return [];
        }

        return SeatPricing::normalize($this->price_bands ?? SeatPricing::single((int) $this->price_cents));
    }

    /**
     * Price for a number of seats per period (personal plans: the flat price).
     */
    public function totalFor(int $seats): int
    {
        return $this->isPerSeat() ? SeatPricing::total($this->bands(), $seats) : (int) $this->price_cents;
    }

    public function minSeats(): int
    {
        return max(1, (int) ($this->min_seats ?? self::DEFAULT_MIN_SEATS));
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return HasMany<Subscription, $this>
     */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /** Billing periods a plan can have, mapped to Stripe's recurring [interval, interval_count]. */
    public const STRIPE_PERIODS = [
        'month' => ['month', 1],
        'quarter' => ['month', 3],
        'year' => ['year', 1],
    ];

    /** Periods new or re-priced org plans may use (prepaid terms, no monthly). */
    public const ORG_PERIODS = ['quarter', 'year'];

    public function isPaid(): bool
    {
        // Org plans: paid when any band costs something (validation keeps
        // price_cents > 0 in that case, so queries on price_cents agree).
        $legacyPrice = $this->isDirty('price_cents') && ! $this->isDirty('price_bands');
        if ($this->isPerSeat() && $this->price_bands !== null && ! $legacyPrice) {
            return ! SeatPricing::isFree($this->price_bands);
        }

        return $this->price_cents > 0;
    }

    /**
     * Org plans are priced per seat by graduated bands (bands()); the org
     * buys a quantity (at least min_seats). Plans are not defined by seat numbers.
     */
    public function isPerSeat(): bool
    {
        return $this->scope === 'organization';
    }

    /**
     * Most seats an org can take on this plan: free org plans are capped by
     * the global config('billing.free_org_max_seats'); paid ones are not.
     */
    public function seatCap(): ?int
    {
        return $this->isPerSeat() && ! $this->isPaid()
            ? max($this->minSeats(), (int) config('billing.free_org_max_seats', 3))
            : null;
    }

    /**
     * Stripe's recurring [interval, interval_count] for this plan's period.
     *
     * @return array{0: string, 1: int}|null
     */
    public function stripeRecurring(): ?array
    {
        return self::STRIPE_PERIODS[$this->billing_period] ?? null;
    }

    /**
     * Our period name for a Stripe recurring interval (null if unsupported).
     */
    public static function periodFromStripe(?string $interval, ?int $count): ?string
    {
        foreach (self::STRIPE_PERIODS as $period => [$i, $c]) {
            if ($i === $interval && $c === (int) ($count ?? 1)) {
                return $period;
            }
        }

        return null;
    }

    /**
     * Free plans are always purchasable; paid ones need a linked Stripe Price.
     */
    protected function isPurchasable(): Attribute
    {
        return Attribute::get(fn () => ! $this->isPaid() || $this->stripe_price_id !== null);
    }

    /**
     * How this plan compares to what was last pushed to / verified in Stripe:
     * not_required (free) · not_synced (paid, no Price) · out_of_sync (linked,
     * but price/period/name differ from the snapshot, or never verified) · synced.
     */
    public function computeStripeSyncStatus(): string
    {
        if (! $this->isPaid()) {
            return self::SYNC_NOT_REQUIRED;
        }

        if ($this->stripe_price_id === null) {
            return self::SYNC_NOT_SYNCED;
        }

        $priceMatches = $this->isPerSeat()
            ? $this->stripe_synced_price_bands !== null
                && SeatPricing::normalize($this->stripe_synced_price_bands) === $this->bands()
            : $this->stripe_synced_price_cents === $this->price_cents;

        $matches = $this->stripe_synced_at !== null
            && $priceMatches
            && $this->stripe_synced_currency === app(Settings::class)->currency()
            && $this->stripe_synced_billing_period === $this->billing_period
            && $this->stripe_synced_name === $this->name;

        return $matches ? self::SYNC_SYNCED : self::SYNC_OUT_OF_SYNC;
    }

    /**
     * Read-only, derived from the global free-plan cap (not a plan setting).
     */
    protected function maxSeats(): Attribute
    {
        return Attribute::get(fn () => $this->seatCap());
    }

    /** The billing currency (super-admin setting), for formatting prices. */
    protected function currency(): Attribute
    {
        return Attribute::get(fn () => app(Settings::class)->currency());
    }

    /** VAT as clients show it ({label, rate, inclusive}; null when off). */
    protected function vat(): Attribute
    {
        return Attribute::get(fn () => app(Vat::class)->present());
    }

    protected function stripeSyncStatus(): Attribute
    {
        return Attribute::get(fn () => $this->computeStripeSyncStatus());
    }
}
