"use client";

import { useRouter, useSearchParams } from "next/navigation";
import { useEffect, useState } from "react";
import { api } from "./api";
import type { CouponSummary, OrgChangePreview, Plan, PlanChangeResult, Subscription, SubscriptionStatus, Vat } from "./types";

/**
 * Billing helpers. The backend decides whether a plan change needs payment
 * (`PUT …/subscription` answers with `result`); the frontend never re-implements
 * billing rules — it just follows the Checkout / Portal redirects.
 */

/**
 * `PUT {path} {plan_id}`. On `result === "checkout"` the browser is sent to
 * Stripe Checkout and the returned promise never resolves (the page unloads).
 */
export async function changePlan(
  path: string,
  planId: string,
  seats?: { quantity?: number; proration_date?: number | null; coupon_code?: string | null },
): Promise<PlanChangeResult> {
  const res = await api.put<PlanChangeResult>(path, { plan_id: planId, ...seats });

  if (res.result === "checkout" && res.checkout_url) {
    window.location.href = res.checkout_url;
    return new Promise<PlanChangeResult>(() => {});
  }

  return res;
}

/** `POST {path}` (a `…/billing/portal` endpoint), then go to the Stripe Customer Portal. */
export async function openPortal(path: string): Promise<void> {
  const { url } = await api.post<{ url: string }>(path);
  window.location.href = url;
  return new Promise<void>(() => {});
}

/** Org change preview: what `PUT /orgs/{slug}/subscription {plan_id, quantity}` would do and cost. */
export async function previewOrgChange(slug: string, planId: string, quantity: number, couponCode?: string | null): Promise<OrgChangePreview> {
  const res = await api.post<{ preview: OrgChangePreview }>(`/orgs/${slug}/subscription/preview`, {
    plan_id: planId,
    quantity,
    ...(couponCode ? { coupon_code: couponCode } : {}),
  });
  return res.preview;
}

/**
 * The billing currency (super-admin setting; plans and previews carry it as
 * `currency`). Components that load plans call setBillingCurrency() so every
 * formatMoney() call on the page shows the same currency.
 */
let billingCurrency = "usd";

export function setBillingCurrency(currency: string | null | undefined) {
  if (currency && /^[a-z]{3}$/i.test(currency)) billingCurrency = currency.toLowerCase();
}

export function formatMoney(cents: number, currency: string = billingCurrency): string {
  try {
    return new Intl.NumberFormat("en-US", {
      style: "currency",
      currency: currency.toUpperCase(),
      minimumFractionDigits: cents % 100 === 0 ? 0 : 2,
      maximumFractionDigits: 2,
    }).format(cents / 100);
  } catch {
    return `${(cents / 100).toLocaleString("en-US")} ${currency.toUpperCase()}`;
  }
}

export function formatPrice(cents: number, period: string | null, currency?: string): string {
  if (cents === 0) return "Free";
  return period ? `${formatMoney(cents, currency)}/${period}` : formatMoney(cents, currency);
}

/** Flat per-seat price: "$30 / seat / quarter". */
export function formatSeatPrice(cents: number, period: string | null, currency?: string): string {
  if (cents === 0) return "Free";
  return `${formatMoney(cents, currency)} / seat${period ? ` / ${period}` : ""}`;
}

/**
 * A plan's headline price. Org plans are priced by seat bands; price_cents is
 * the total at the plan's minimum seats: "From $1,000 / year".
 */
export function formatPlanPrice(
  plan: Pick<Plan, "scope" | "price_cents" | "billing_period"> & { currency?: string; vat?: Vat | null },
): string {
  if (plan.price_cents === 0) return "Free";
  const price =
    plan.scope !== "organization"
      ? formatPrice(plan.price_cents, plan.billing_period, plan.currency)
      : `From ${formatMoney(plan.price_cents, plan.currency)}${plan.billing_period ? ` / ${plan.billing_period}` : ""}`;
  return `${price}${vatSuffix(plan.vat)}`;
}

/** " + VAT" (added on top) or " incl. VAT" (already in the price); "" when VAT is off. */
export function vatSuffix(vat: Vat | null | undefined): string {
  if (!vat) return "";
  return vat.inclusive ? ` incl. ${vat.label}` : ` + ${vat.label}`;
}

export function formatDate(iso: string | null | undefined): string {
  if (!iso) return "";
  return new Date(iso).toLocaleDateString(undefined, { year: "numeric", month: "short", day: "numeric" });
}

export function isPaidPlan(plan: Pick<Plan, "price_cents">): boolean {
  return plan.price_cents > 0;
}

/** Success message after a non-checkout plan change. */
export function planChangeNotice(
  result: PlanChangeResult["result"],
  subscription: Subscription | null,
  target: Plan,
): string {
  if (result === "scheduled") {
    const current = subscription?.plan.name ?? "Your plan";
    const until = subscription?.current_period_end ? ` until ${formatDate(subscription.current_period_end)}` : "";
    return `${current} stays active${until}, then switches to ${subscription?.next_plan?.name ?? target.name}.`;
  }
  if (result === "resumed") return `${target.name} will keep renewing.`;
  return `You're now on ${subscription?.plan.name ?? target.name}.`;
}

/** Statuses where the last payment failed and plan changes are blocked (409 `billing_issue`). */
export function hasBillingIssue(status: SubscriptionStatus | undefined): boolean {
  return status === "past_due" || status === "unpaid" || status === "incomplete";
}

/**
 * Reads `?billing=success|canceled` (set by /billing/return or Stripe's cancel URL),
 * remembers it, and strips it from the URL. Callers must sit inside `<Suspense>`.
 */
export function useBillingFlag(basePath: string): "success" | "canceled" | null {
  const params = useSearchParams();
  const router = useRouter();
  const [flag, setFlag] = useState<"success" | "canceled" | null>(null);

  useEffect(() => {
    const value = params.get("billing");
    if (value === "success" || value === "canceled") {
      setFlag(value);
      router.replace(basePath);
    }
  }, [params, router, basePath]);

  return flag;
}

/** POST /coupons/check: is the code valid for this plan, and the first payment with it. */
export async function checkCoupon(code: string, planId: string, quantity?: number) {
  const res = await api.post<{
    coupon: CouponSummary & { before_cents: number; after_cents: number; tax: { tax_cents: number; total_cents: number } };
  }>("/coupons/check", { code, plan_id: planId, ...(quantity ? { quantity } : {}) });
  return res.coupon;
}
