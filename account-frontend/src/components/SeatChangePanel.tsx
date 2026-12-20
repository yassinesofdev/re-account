"use client";

import { useEffect, useState } from "react";
import { ApiError } from "@/lib/api";
import { changePlan, formatDate, formatMoney, formatPlanPrice, isPaidPlan, previewOrgChange, setBillingCurrency, vatSuffix } from "@/lib/billing";
import { bandLabel, nextSeatCost, seatTotal } from "@/lib/seatPricing";
import type { OrgChangePreview, Plan, PlanChangeResult } from "@/lib/types";
import { BillingErrorBanner } from "./BillingStatus";
import { CouponField } from "./CouponField";
import { Banner, Button } from "./ui";

export type SeatChangeMode = "plan" | "add" | "reduce";

const TITLES: Record<SeatChangeMode, string> = {
  plan: "Choose seats",
  add: "Add seats",
  reduce: "Reduce seats",
};

/** Confirm button label, from what the backend says the change is. */
function confirmLabel(preview: OrgChangePreview | null, plan: Plan): string {
  if (!preview) return "Confirm";
  switch (preview.action) {
    case "subscribe":
      return "Continue to payment";
    case "add_product":
    case "add_seats":
    case "change_plan":
      return preview.amount_due_now_cents > 0 ? `Pay ${formatMoney(preview.amount_due_now_cents)} now` : "Confirm";
    case "reduce_seats":
      return `Reduce from ${formatDate(preview.effective_at)}`;
    case "downgrade":
      return `Switch to ${plan.name} at renewal`;
    case "keep_seats":
      return `Keep ${preview.quantity} seats`;
    case "none":
      return "No change";
    default:
      return "Save";
  }
}

/** One line under the total explaining when money moves (with the VAT part, when VAT is on). */
function chargeNote(preview: OrgChangePreview): string {
  const note = baseChargeNote(preview);
  if (!preview.vat || preview.tax_now_cents <= 0) return note;
  const vat = `Includes ${formatMoney(preview.tax_now_cents)} ${preview.vat.label} (${preview.vat.rate}%).`;
  return `${note} ${vat}`;
}

function baseChargeNote(preview: OrgChangePreview): string {
  switch (preview.action) {
    case "subscribe":
      return `You pay ${formatMoney(preview.amount_due_now_cents)} today at checkout. Your billing date is set to today.`;
    case "add_product":
      return `Due today: ${formatMoney(preview.amount_due_now_cents)} (prorated to your billing date${
        preview.renews_at ? `, ${formatDate(preview.renews_at)}` : ""
      }). Same invoice as your other products from then on.`;
    case "add_seats":
      return `Due today: ${formatMoney(preview.amount_due_now_cents)}, prorated until ${formatDate(preview.renews_at)}.`;
    case "change_plan":
      return `Due today: ${formatMoney(preview.amount_due_now_cents)} (prorated difference).`;
    case "reduce_seats":
      return `You keep your current seats until ${formatDate(preview.effective_at)}. No refund for the current period.`;
    case "downgrade":
      return `Your paid plan stays active until ${formatDate(preview.effective_at)}.`;
    case "update_free":
      return "Free plan: no payment.";
    default:
      return "Nothing is charged.";
  }
}

/**
 * Seat picker with a live total and the backend's preview (Stripe's prorated
 * amount for added seats / co-termed products). Confirm sends the same
 * {plan_id, quantity, proration_date} to PUT /orgs/{slug}/subscription.
 */
export function SeatChangePanel({
  slug,
  plan,
  mode,
  initialQuantity,
  minQuantity,
  maxQuantity,
  seatsUsed,
  onDone,
  onCancel,
}: {
  slug: string;
  plan: Plan;
  mode: SeatChangeMode;
  initialQuantity: number;
  minQuantity: number;
  maxQuantity: number | null;
  seatsUsed: number;
  onDone: (result: PlanChangeResult, preview: OrgChangePreview | null) => void;
  onCancel: () => void;
}) {
  // Picking a plan: its own minimum applies (min_seats is per plan).
  const minSeats = mode === "plan" ? Math.max(minQuantity, plan.min_seats ?? 1) : minQuantity;
  const [quantity, setQuantity] = useState(Math.max(initialQuantity, minSeats));
  const [preview, setPreview] = useState<OrgChangePreview | null>(null);
  const [previewError, setPreviewError] = useState<ApiError | null>(null);
  const [loadingPreview, setLoadingPreview] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);
  // A discount code, checked by the preview (422 coupon_code when refused).
  const [couponCode, setCouponCode] = useState<string | null>(null);

  const clamp = (n: number) => Math.max(minSeats, maxQuantity != null ? Math.min(maxQuantity, n) : n);
  const paid = isPaidPlan(plan);
  // Seat bands (graduated): same maths as the backend's SeatPricing.
  const bands = plan.price_bands ?? [{ up_to: null, flat_cents: null, unit_cents: plan.price_cents }];
  const liveTotal = seatTotal(bands, quantity);
  const nextSeat = nextSeatCost(bands, quantity);

  useEffect(() => setBillingCurrency(plan.currency), [plan.currency]);

  useEffect(() => {
    let cancelled = false;
    setLoadingPreview(true);
    setPreviewError(null);
    const timer = setTimeout(async () => {
      try {
        const res = await previewOrgChange(slug, plan.id, quantity, couponCode);
        if (!cancelled) {
          setBillingCurrency(res.currency);
          setPreview(res);
        }
      } catch (err) {
        if (!cancelled) {
          setPreview(null);
          setPreviewError(err instanceof ApiError ? err : new ApiError(0, "Could not load the price preview."));
        }
      } finally {
        if (!cancelled) setLoadingPreview(false);
      }
    }, 250);
    return () => {
      cancelled = true;
      clearTimeout(timer);
    };
  }, [slug, plan.id, quantity, couponCode]);

  async function confirm() {
    setSubmitting(true);
    setError(null);
    try {
      const res = await changePlan(`/orgs/${slug}/subscription`, plan.id, {
        quantity,
        proration_date: preview?.proration_date ?? null,
        coupon_code: couponCode,
      });
      onDone(res, preview);
    } catch (err) {
      setError(err instanceof ApiError ? err : new ApiError(0, "Could not update seats."));
    } finally {
      setSubmitting(false);
    }
  }

  const atMin = quantity <= minSeats;
  const atMax = maxQuantity != null && quantity >= maxQuantity;
  const blocked = !preview || preview.action === "none" || loadingPreview;

  return (
    <div className="space-y-4 rounded-2xl border border-border bg-surface p-5">
      <div className="flex flex-wrap items-baseline justify-between gap-2">
        <h3 className="font-semibold text-foreground">
          {TITLES[mode]} · {plan.name}
        </h3>
        <span className="text-sm text-muted tabular-nums">{formatPlanPrice(plan)}</span>
      </div>

      <div className="flex flex-wrap items-center gap-4">
        <div className="inline-flex items-center rounded-full border border-border" role="group" aria-label="Seats">
          <button
            type="button"
            aria-label="Fewer seats"
            disabled={atMin}
            onClick={() => setQuantity((q) => clamp(q - 1))}
            className="h-9 w-9 rounded-full text-lg text-foreground transition-colors hover:bg-surface-hover disabled:opacity-30"
          >
            −
          </button>
          <input
            type="number"
            aria-label="Number of seats"
            value={quantity}
            min={minSeats}
            max={maxQuantity ?? undefined}
            onChange={(e) => {
              const n = Number(e.target.value);
              if (Number.isFinite(n) && n > 0) setQuantity(clamp(Math.round(n)));
            }}
            className="w-14 bg-transparent text-center text-base font-semibold text-foreground tabular-nums focus:outline-none [appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none"
          />
          <button
            type="button"
            aria-label="More seats"
            disabled={atMax}
            onClick={() => setQuantity((q) => clamp(q + 1))}
            className="h-9 w-9 rounded-full text-lg text-foreground transition-colors hover:bg-surface-hover disabled:opacity-30"
          >
            +
          </button>
        </div>
        <div>
          <p className="text-2xl font-semibold text-foreground tabular-nums">
            {paid ? formatMoney(liveTotal) : "Free"}
            {paid && plan.billing_period && <span className="text-sm font-normal text-muted"> / {plan.billing_period}</span>}
            {paid && plan.vat && <span className="text-sm font-normal text-muted">{vatSuffix(plan.vat)}</span>}
          </p>
          <p className="text-xs text-muted tabular-nums">
            {quantity} seats · {seatsUsed} in use · min {minSeats}
            {maxQuantity != null ? ` · max ${maxQuantity}` : ""}
            {paid && nextSeat > 0 && ` · next seat +${formatMoney(nextSeat)}`}
          </p>
        </div>
      </div>

      {paid && preview && preview.breakdown.length > 1 && (
        <p className="text-xs text-muted tabular-nums">
          {preview.breakdown
            .map((line) => `Seats ${bandLabel(line.from, line.from + line.seats - 1)}: ${formatMoney(line.amount_cents)}`)
            .join(" · ")}
        </p>
      )}

      {mode === "reduce" && minQuantity > (plan.min_seats ?? 1) && atMin && (
        <p className="text-sm text-muted">
          {seatsUsed} seats are in use (assigned members and pending invites). Free some up on the Members page to go lower.
        </p>
      )}

      {paid && (
        <CouponField
          applied={couponCode}
          description={
            preview?.coupon
              ? `${preview.coupon.description}${
                  preview.coupon.applies === "next_invoice"
                    ? " · from your next invoice"
                    : preview.coupon.discount_cents
                      ? ` · −${formatMoney(preview.coupon.discount_cents)} today`
                      : ""
                }`
              : null
          }
          onApply={async (code) => {
            await previewOrgChange(slug, plan.id, quantity, code); // throws 422 coupon_code when refused
            setCouponCode(code);
          }}
          onRemove={() => setCouponCode(null)}
        />
      )}

      <div className="min-h-[1.25rem] text-sm text-muted tabular-nums" aria-live="polite">
        {loadingPreview && !preview && "Calculating…"}
        {preview && !previewError && chargeNote(preview)}
      </div>

      {previewError && <PreviewError error={previewError} />}
      {error && <BillingErrorBanner error={error} targetPlanName={plan.name} membersHref={`/orgs/${slug}/members`} />}

      <div className="flex flex-wrap gap-2">
        <Button onClick={confirm} loading={submitting} disabled={blocked}>
          {confirmLabel(preview, plan)}
        </Button>
        <Button variant="ghost" onClick={onCancel}>
          Cancel
        </Button>
      </div>
    </div>
  );
}

function PreviewError({ error }: { error: ApiError }) {
  if (error.code === "billing_unavailable") {
    return (
      <Banner variant="info">
        Payments aren&apos;t available right now, so the prorated price can&apos;t be calculated. Try again later.
      </Banner>
    );
  }
  return <BillingErrorBanner error={error} />;
}
