"use client";

import { formatMoney } from "@/lib/billing";
import { bandLabel, bandRanges, type SeatBand } from "@/lib/seatPricing";

/** Read-only seat-band table: "Seats · Flat · Per seat". Used by PlanPicker and the admin editor preview. */
export function SeatBandsTable({ bands, currency, period }: { bands: SeatBand[]; currency?: string; period?: string | null }) {
  return (
    <table className="w-full text-xs tabular-nums">
      <thead className="text-left text-muted">
        <tr>
          <th className="py-1 pr-3 font-medium">Seats</th>
          <th className="py-1 pr-3 font-medium">Flat</th>
          <th className="py-1 font-medium">Per seat</th>
        </tr>
      </thead>
      <tbody className="text-foreground">
        {bandRanges(bands).map((band) => (
          <tr key={band.from} className="border-t border-border">
            <td className="py-1 pr-3">{bandLabel(band.from, band.up_to)}</td>
            <td className="py-1 pr-3">{band.flat_cents ? formatMoney(band.flat_cents, currency) : "—"}</td>
            <td className="py-1">{band.unit_cents ? formatMoney(band.unit_cents, currency) : "—"}</td>
          </tr>
        ))}
      </tbody>
      {period && (
        <tfoot>
          <tr>
            <td colSpan={3} className="pt-1 text-muted">
              Prices per {period}. Each band adds to the ones before it.
            </td>
          </tr>
        </tfoot>
      )}
    </table>
  );
}
