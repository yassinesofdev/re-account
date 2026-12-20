<?php

namespace App\Support;

/**
 * Graduated seat bands for org plans (.project/plans/seat-bands.md).
 *
 * A band is ['up_to' => int|null, 'flat_cents' => int|null, 'unit_cents' => int|null].
 * Bands are contiguous: a band starts at the previous band's up_to + 1 (the
 * first at seat 1); only the last band is open-ended (up_to null). The price
 * for N seats is the sum, over every band N reaches, of its flat amount plus
 * its per-seat amount × the seats of N inside it. This is exactly Stripe's
 * graduated tiered pricing (tiers_mode=graduated), so local totals match what
 * Stripe bills. The frontend mirror is account-frontend/src/lib/seatPricing.ts;
 * both are checked against tests/Fixtures/seat-pricing.json.
 */
final class SeatPricing
{
    public const MAX_BANDS = 20;

    /**
     * @param  array<int, array<string, mixed>>  $bands
     */
    public static function total(array $bands, int $seats): int
    {
        return array_sum(array_column(self::breakdown($bands, $seats), 'amount_cents'));
    }

    /**
     * One line per band reached by $seats.
     *
     * @param  array<int, array<string, mixed>>  $bands
     * @return array<int, array{from: int, to: ?int, seats: int, flat_cents: int, unit_cents: int, amount_cents: int}>
     */
    public static function breakdown(array $bands, int $seats): array
    {
        $lines = [];
        $from = 1;

        foreach (self::normalize($bands) as $band) {
            if ($seats < $from) {
                break;
            }

            $to = $band['up_to'];
            $inBand = ($to === null ? $seats : min($seats, $to)) - $from + 1;
            $flat = (int) ($band['flat_cents'] ?? 0);
            $unit = (int) ($band['unit_cents'] ?? 0);

            $lines[] = [
                'from' => $from,
                'to' => $to,
                'seats' => $inBand,
                'flat_cents' => $flat,
                'unit_cents' => $unit,
                'amount_cents' => $flat + $unit * $inBand,
            ];

            if ($to === null) {
                break;
            }
            $from = $to + 1;
        }

        return $lines;
    }

    /**
     * What one more seat costs on top of $seats (the band difference).
     *
     * @param  array<int, array<string, mixed>>  $bands
     */
    public static function nextSeat(array $bands, int $seats): int
    {
        return self::total($bands, $seats + 1) - self::total($bands, $seats);
    }

    /**
     * @param  array<int, array<string, mixed>>  $bands
     */
    public static function isFree(array $bands): bool
    {
        foreach ($bands as $band) {
            if ((int) ($band['flat_cents'] ?? 0) > 0 || (int) ($band['unit_cents'] ?? 0) > 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * The legacy flat per-seat price as one open band.
     *
     * @return array<int, array{up_to: null, flat_cents: null, unit_cents: int}>
     */
    public static function single(int $unitCents): array
    {
        return [['up_to' => null, 'flat_cents' => null, 'unit_cents' => $unitCents]];
    }

    /**
     * Canonical shape (ints or nulls, fixed keys, 0 → null) so two
     * equal band lists compare equal.
     *
     * @param  array<int, array<string, mixed>>  $bands
     * @return array<int, array{up_to: ?int, flat_cents: ?int, unit_cents: ?int}>
     */
    public static function normalize(array $bands): array
    {
        return array_values(array_map(fn ($b) => [
            'up_to' => isset($b['up_to']) && $b['up_to'] !== '' ? (int) $b['up_to'] : null,
            'flat_cents' => isset($b['flat_cents']) && (int) $b['flat_cents'] > 0 ? (int) $b['flat_cents'] : null,
            'unit_cents' => isset($b['unit_cents']) && (int) $b['unit_cents'] > 0 ? (int) $b['unit_cents'] : null,
        ], $bands));
    }

    /**
     * Stripe graduated tiers for these bands (up_to "inf" on the last).
     *
     * @param  array<int, array<string, mixed>>  $bands
     * @return array<int, array<string, int|string>>
     */
    public static function toStripeTiers(array $bands): array
    {
        return array_map(fn ($b) => array_filter([
            'up_to' => $b['up_to'] ?? 'inf',
            'flat_amount' => $b['flat_cents'],
            'unit_amount' => $b['unit_cents'] ?? 0,
        ], fn ($v) => $v !== null), self::normalize($bands));
    }

    /**
     * Seat bands from a Stripe Price's tiers (null when it isn't graduated),
     * or one open band for a per-unit Price.
     *
     * @param  array<string, mixed>|\ArrayAccess<string, mixed>  $price
     * @return array<int, array{up_to: ?int, flat_cents: ?int, unit_cents: ?int}>|null
     */
    public static function fromStripePrice($price): ?array
    {
        $scheme = $price['billing_scheme'] ?? 'per_unit';

        if ($scheme === 'per_unit') {
            return isset($price['unit_amount']) ? self::single((int) $price['unit_amount']) : null;
        }

        if (($price['tiers_mode'] ?? null) !== 'graduated' || empty($price['tiers'])) {
            return null;
        }

        $bands = [];
        foreach ($price['tiers'] as $tier) {
            $bands[] = [
                'up_to' => $tier['up_to'] ?? null,
                'flat_cents' => $tier['flat_amount'] ?? null,
                'unit_cents' => $tier['unit_amount'] ?? null,
            ];
        }

        return self::normalize($bands);
    }

    /**
     * Problems with a band list, keyed like Laravel validation errors
     * (price_bands.N.field). Empty when valid.
     *
     * @param  array<int, mixed>  $bands
     * @return array<string, string>
     */
    public static function errors(array $bands, int $minSeats = 1): array
    {
        $errors = [];
        $count = count($bands);

        if ($count === 0) {
            return ['price_bands' => 'Add at least one seat band.'];
        }
        if ($count > self::MAX_BANDS) {
            return ['price_bands' => 'Use at most '.self::MAX_BANDS.' seat bands.'];
        }

        $prev = 0;
        foreach (array_values($bands) as $i => $band) {
            if (! is_array($band)) {
                $errors["price_bands.{$i}"] = 'Each band needs seats and amounts.';

                continue;
            }

            $last = $i === $count - 1;
            $upTo = $band['up_to'] ?? null;

            if ($last && $upTo !== null && $upTo !== '') {
                $errors["price_bands.{$i}.up_to"] = 'The last band has no upper limit ("and up").';
            } elseif (! $last) {
                if (! is_numeric($upTo) || (int) $upTo != $upTo) {
                    $errors["price_bands.{$i}.up_to"] = 'Enter the last seat of this band.';
                } elseif ((int) $upTo <= $prev) {
                    $errors["price_bands.{$i}.up_to"] = 'Must be more than '.($prev ?: 0).' (bands go up).';
                } else {
                    $prev = (int) $upTo;
                }
            }

            foreach (['flat_cents', 'unit_cents'] as $field) {
                $v = $band[$field] ?? null;
                if ($v !== null && $v !== '' && (! is_numeric($v) || (int) $v != $v || (int) $v < 0)) {
                    $errors["price_bands.{$i}.{$field}"] = 'Enter an amount of 0 or more.';
                }
            }
        }

        if ($errors === []) {
            $normal = self::normalize($bands);
            if (! self::isFree($normal) && self::total($normal, max(1, $minSeats)) === 0) {
                $errors['price_bands'] = 'A paid plan must cost something at its minimum seats; make every band 0 for a free plan.';
            }
        }

        return $errors;
    }
}
