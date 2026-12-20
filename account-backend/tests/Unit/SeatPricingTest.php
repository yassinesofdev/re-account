<?php

namespace Tests\Unit;

use App\Support\SeatPricing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SeatPricingTest extends TestCase
{
    /** @return array<string, array{0: array<int, array<string, mixed>>, 1: int, 2: int}> */
    public static function fixtureTotals(): array
    {
        $fixture = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/seat-pricing.json'), true);
        $rows = [];

        foreach ($fixture['cases'] as $case) {
            foreach ($case['totals'] as $seats => $total) {
                $rows["{$case['name']} × {$seats}"] = [$case['bands'], (int) $seats, $total];
            }
        }

        return $rows;
    }

    #[DataProvider('fixtureTotals')]
    public function test_total_matches_the_shared_fixture(array $bands, int $seats, int $total): void
    {
        $this->assertSame($total, SeatPricing::total($bands, $seats));
    }

    public function test_owner_example_next_seat_is_the_band_difference(): void
    {
        $bands = $this->owner();

        $this->assertSame(4000, SeatPricing::nextSeat($bands, 5)); // 6 − 5 seats
        $this->assertSame(20000, SeatPricing::nextSeat($bands, 2));
        $this->assertSame(0, SeatPricing::nextSeat($bands, 1));
    }

    public function test_breakdown_lists_each_band_reached(): void
    {
        $lines = SeatPricing::breakdown($this->owner(), 5);

        $this->assertCount(4, $lines);
        $this->assertSame(['from' => 1, 'to' => 2, 'seats' => 2, 'flat_cents' => 100000, 'unit_cents' => 0, 'amount_cents' => 100000], $lines[0]);
        $this->assertSame(['from' => 5, 'to' => null, 'seats' => 1, 'flat_cents' => 0, 'unit_cents' => 4000, 'amount_cents' => 4000], $lines[3]);
    }

    public function test_valid_bands_have_no_errors(): void
    {
        $this->assertSame([], SeatPricing::errors($this->owner(), 2));
        $this->assertSame([], SeatPricing::errors(SeatPricing::single(0), 2));
    }

    public function test_invalid_bands_are_reported_per_field(): void
    {
        $this->assertArrayHasKey('price_bands', SeatPricing::errors([], 2));

        // Not ascending.
        $errors = SeatPricing::errors([
            ['up_to' => 3, 'unit_cents' => 100],
            ['up_to' => 3, 'unit_cents' => 100],
            ['up_to' => null, 'unit_cents' => 100],
        ]);
        $this->assertArrayHasKey('price_bands.1.up_to', $errors);

        // Last band must be open; earlier ones closed.
        $this->assertArrayHasKey('price_bands.1.up_to', SeatPricing::errors([['up_to' => 2, 'unit_cents' => 1], ['up_to' => 9, 'unit_cents' => 1]]));
        $this->assertArrayHasKey('price_bands.0.up_to', SeatPricing::errors([['up_to' => null, 'unit_cents' => 1], ['up_to' => null, 'unit_cents' => 1]]));

        // Negative or fractional amounts.
        $this->assertArrayHasKey('price_bands.0.unit_cents', SeatPricing::errors([['up_to' => null, 'unit_cents' => -1]]));
        $this->assertArrayHasKey('price_bands.0.flat_cents', SeatPricing::errors([['up_to' => null, 'flat_cents' => 1.5]]));

        // Too many bands.
        $many = array_map(fn ($i) => ['up_to' => $i, 'unit_cents' => 1], range(1, SeatPricing::MAX_BANDS));
        $many[] = ['up_to' => null, 'unit_cents' => 1];
        $this->assertArrayHasKey('price_bands', SeatPricing::errors($many));

        // Paid later but free at the minimum seats.
        $this->assertArrayHasKey('price_bands', SeatPricing::errors([['up_to' => 2, 'unit_cents' => 0], ['up_to' => null, 'unit_cents' => 500]], 2));
    }

    public function test_normalize_makes_equal_lists_compare_equal(): void
    {
        $this->assertSame(
            SeatPricing::normalize([['up_to' => '2', 'flat_cents' => 0, 'unit_cents' => '300']]),
            SeatPricing::normalize([['unit_cents' => 300, 'up_to' => 2]]),
        );
    }

    /** @return array<int, array<string, mixed>> */
    private function owner(): array
    {
        return [
            ['up_to' => 2, 'flat_cents' => 100000, 'unit_cents' => null],
            ['up_to' => 3, 'unit_cents' => 20000],
            ['up_to' => 4, 'unit_cents' => 5000],
            ['up_to' => null, 'unit_cents' => 4000],
        ];
    }
}
