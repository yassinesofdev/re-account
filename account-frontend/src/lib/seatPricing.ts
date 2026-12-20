/**
 * Graduated seat bands for org plans: the frontend mirror of the backend's
 * App\Support\SeatPricing (checked against account-backend/tests/Fixtures/seat-pricing.json).
 *
 * A band starts at the previous band's `up_to` + 1 (the first at seat 1); only
 * the last band is open-ended (`up_to: null`). The price for N seats is the sum,
 * over every band N reaches, of its flat amount plus its per-seat amount × the
 * seats of N inside it (Stripe's graduated tiers).
 */

export type SeatBand = {
  up_to: number | null;
  flat_cents: number | null;
  unit_cents: number | null;
};

export type SeatBreakdownLine = {
  from: number;
  to: number | null;
  seats: number;
  flat_cents: number;
  unit_cents: number;
  amount_cents: number;
};

export function seatBreakdown(bands: SeatBand[], seats: number): SeatBreakdownLine[] {
  const lines: SeatBreakdownLine[] = [];
  let from = 1;

  for (const band of bands) {
    if (seats < from) break;
    const to = band.up_to;
    const inBand = (to == null ? seats : Math.min(seats, to)) - from + 1;
    const flat = band.flat_cents ?? 0;
    const unit = band.unit_cents ?? 0;
    lines.push({ from, to, seats: inBand, flat_cents: flat, unit_cents: unit, amount_cents: flat + unit * inBand });
    if (to == null) break;
    from = to + 1;
  }

  return lines;
}

export function seatTotal(bands: SeatBand[], seats: number): number {
  return seatBreakdown(bands, seats).reduce((sum, line) => sum + line.amount_cents, 0);
}

/** What one more seat adds on top of `seats` (the band difference). */
export function nextSeatCost(bands: SeatBand[], seats: number): number {
  return seatTotal(bands, seats + 1) - seatTotal(bands, seats);
}

/** Bands with "from" seats filled in, for display. */
export function bandRanges(bands: SeatBand[]): Array<SeatBand & { from: number }> {
  let from = 1;
  return bands.map((band) => {
    const row = { ...band, from };
    if (band.up_to != null) from = band.up_to + 1;
    return row;
  });
}

/** "1–2", "3", "5+" */
export function bandLabel(from: number, to: number | null): string {
  if (to == null) return `${from}+`;
  return from === to ? `${from}` : `${from}–${to}`;
}
