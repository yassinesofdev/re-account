<?php

use App\Services\Settings;
use App\Support\SeatPricing;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Graduated seat bands for org plans (.project/plans/seat-bands.md).
 *
 * - price_bands: [{up_to, flat_cents, unit_cents}] (org plans; null for personal).
 * - min_seats: per-plan minimum (was the constant OrgBillingService::MIN_SEATS = 2).
 * - org plans' price_cents now holds the "from" price (total at min_seats).
 * - snapshot gains the bands and the currency Stripe holds, so band or
 *   currency changes read out_of_sync.
 *
 * Existing org plans become one open band at their old per-seat price (owner
 * decision 2026-11-24: no paying clients yet, migrate directly).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->json('price_bands')->nullable();
            $table->unsignedSmallInteger('min_seats')->default(2);
            $table->json('stripe_synced_price_bands')->nullable();
            $table->string('stripe_synced_currency', 3)->nullable();
        });

        self::backfill();
    }

    public static function backfill(): void
    {
        try {
            $currency = app(Settings::class)->currency();
        } catch (Throwable) {
            $currency = strtolower((string) config('credits.defaults.currency', 'usd'));
        }

        DB::table('plans')->orderBy('id')->each(function ($plan) use ($currency) {
            $update = [];

            if ($plan->scope === 'organization' && $plan->price_bands === null) {
                $bands = SeatPricing::single((int) $plan->price_cents);
                $update['price_bands'] = json_encode($bands);
                $update['price_cents'] = SeatPricing::total($bands, 2);

                if ($plan->stripe_synced_price_cents !== null) {
                    $synced = SeatPricing::single((int) $plan->stripe_synced_price_cents);
                    $update['stripe_synced_price_bands'] = json_encode($synced);
                    $update['stripe_synced_price_cents'] = SeatPricing::total($synced, 2);
                }
            }

            if ($plan->stripe_synced_at !== null && $plan->stripe_synced_currency === null) {
                $update['stripe_synced_currency'] = $currency;
            }

            if ($update !== []) {
                DB::table('plans')->where('id', $plan->id)->update($update);
            }
        });
    }

    public function down(): void
    {
        // Back to a flat per-seat price: the last band's per-seat amount.
        DB::table('plans')->where('scope', 'organization')->whereNotNull('price_bands')->orderBy('id')
            ->each(function ($plan) {
                $bands = json_decode($plan->price_bands, true) ?: [];
                $last = end($bands) ?: [];
                DB::table('plans')->where('id', $plan->id)->update(['price_cents' => (int) ($last['unit_cents'] ?? 0)]);
            });

        Schema::table('plans', function (Blueprint $table) {
            $table->dropColumn(['price_bands', 'min_seats', 'stripe_synced_price_bands', 'stripe_synced_currency']);
        });
    }
};
