"use client";

import { useCallback, useEffect, useState } from "react";
import { api, ApiError } from "@/lib/api";
import { changePlan, checkCoupon, formatDate, hasBillingIssue, planChangeNotice } from "@/lib/billing";
import type { Plan, Subscription } from "@/lib/types";
import { BillingErrorBanner } from "./BillingStatus";
import { CouponField } from "./CouponField";
import { PlanPicker } from "./PlanPicker";
import { AnchorButton, Banner, Button, Card } from "./ui";

/** One product in the personal store (`GET /store`). */
export type StoreProduct = {
  id: string;
  name: string;
  slug: string;
  description: string | null;
  /** Where "Open" goes (the product's app; it signs in through RE-Account). */
  app_url: string | null;
  /** The product sells personal (solo) plans. */
  has_personal_plans: boolean;
  /** The user's personal subscription to it (may be ended), or null. */
  subscription: Subscription | null;
  /** The personal subscription grants access now. */
  entitled: boolean;
  /** Orgs where the user has a seat for it, with "Open in <org>" on the org's host. */
  org_access: { org_id: string; org_name: string; org_slug: string; app_url: string | null }[];
};

/** The user's products in one org (`GET /store` organizations). */
export type StoreOrg = {
  id: string;
  name: string;
  slug: string;
  /** Suspended orgs open no products. */
  suspended: boolean;
  products: { id: string; name: string; slug: string; description: string | null; app_url: string | null }[];
};

/** `GET /store`, shared by the Products and Organizations sections of the dashboard. */
export function useStore() {
  const [products, setProducts] = useState<StoreProduct[] | null>(null);
  const [organizations, setOrganizations] = useState<StoreOrg[] | null>(null);

  const reload = useCallback(async () => {
    const res = await api.get<{ products: StoreProduct[]; organizations: StoreOrg[] }>("/store");
    setProducts(res.products);
    setOrganizations(res.organizations ?? []);
  }, []);

  useEffect(() => {
    reload().catch(() => {
      setProducts([]);
      setOrganizations([]);
    });
  }, [reload]);

  return { products, organizations, reload };
}

/** A free personal plan that is no longer offered (no free personal plans since 2026-11-26). */
function isRetiredFree(subscription: Subscription | null): boolean {
  return Boolean(subscription && subscription.plan.price_cents === 0 && !subscription.plan.is_active);
}

function planLine(product: StoreProduct): string {
  const sub = product.subscription;
  if (!product.entitled || !sub) {
    if (product.org_access.length === 1) return `Through ${product.org_access[0].org_name}`;
    if (product.org_access.length > 1) return `Through ${product.org_access.length} organizations`;
    return product.has_personal_plans ? "No plan" : "Not sold to individuals yet";
  }
  if (isRetiredFree(sub)) return "Free (retired)";
  if (hasBillingIssue(sub.status)) return `${sub.plan.name} · payment issue`;
  if (sub.cancel_at_period_end && sub.current_period_end) return `${sub.plan.name} · ends ${formatDate(sub.current_period_end)}`;
  if (sub.is_paid && sub.current_period_end) return `${sub.plan.name} · renews ${formatDate(sub.current_period_end)}`;
  return sub.plan.name;
}

/**
 * Personal-context store: every product, from the DB. Without a personal plan → "Buy as solo"
 * (the personal plan picker; paid plans go through Stripe Checkout). With one → "Open" + "Upgrade".
 * A product the user has through an org → "Open in <org>" on that org's host (owner 2026-12-04).
 * The account itself is not a plan.
 */
export function ProductStore({ products, reload }: { products: StoreProduct[] | null; reload: () => Promise<void> }) {
  const [openId, setOpenId] = useState<string | null>(null);
  const [switchingPlanId, setSwitchingPlanId] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [error, setError] = useState<ApiError | null>(null);
  const [coupon, setCoupon] = useState<{ code: string; description: string } | null>(null);

  async function select(plan: Plan) {
    setSwitchingPlanId(plan.id);
    setNotice(null);
    setError(null);
    try {
      const res = await changePlan("/profile/subscription", plan.id, { coupon_code: coupon?.code ?? null });
      setNotice(planChangeNotice(res.result, res.subscription, plan));
      setOpenId(null);
      await reload();
    } catch (err) {
      setError(err instanceof ApiError ? err : new ApiError(0, "Could not change the plan."));
    } finally {
      setSwitchingPlanId(null);
    }
  }

  if (products === null) {
    return (
      <div className="grid gap-3 sm:grid-cols-2" aria-hidden>
        {[0, 1].map((i) => (
          <div key={i} className="h-32 animate-pulse rounded-2xl border border-border bg-surface" />
        ))}
      </div>
    );
  }

  if (products.length === 0) {
    return <Card className="text-center text-sm text-muted">No products are available yet.</Card>;
  }

  return (
    <div className="space-y-3">
      {notice && <Banner variant="success">{notice}</Banner>}
      {error && <BillingErrorBanner error={error} />}

      <div className="grid gap-3 sm:grid-cols-2">
        {products.map((product) => {
          const open = openId === product.id;
          const hasPlan = product.entitled && product.subscription !== null;
          const canBuy = product.has_personal_plans;
          const viaOrg = product.org_access.filter((a) => a.app_url);

          return (
            <Card key={product.id} className={`flex flex-col gap-3 ${open ? "sm:col-span-2" : ""}`}>
              <div className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                  <p className="font-medium text-foreground">{product.name}</p>
                  {product.description && <p className="mt-0.5 text-sm text-muted">{product.description}</p>}
                </div>
                <span
                  className={`shrink-0 rounded-full px-2 py-0.5 text-xs ${
                    hasPlan || viaOrg.length > 0 ? "bg-emerald-500/10 text-emerald-500" : "bg-surface-hover text-muted"
                  }`}
                >
                  {planLine(product)}
                </span>
              </div>

              <div className="mt-auto flex flex-wrap gap-2">
                {hasPlan && product.app_url && (
                  <AnchorButton href={product.app_url} variant="primary">
                    Open
                  </AnchorButton>
                )}
                {viaOrg.map((a, i) => (
                  <AnchorButton key={a.org_id} href={a.app_url!} variant={!hasPlan && i === 0 ? "primary" : "secondary"}>
                    Open in {a.org_name}
                  </AnchorButton>
                ))}
                {hasPlan
                  ? canBuy && (
                      <Button variant="secondary" onClick={() => setOpenId(open ? null : product.id)}>
                        {open ? "Close" : "Upgrade"}
                      </Button>
                    )
                  : (canBuy || viaOrg.length === 0) && (
                      <Button
                        variant={viaOrg.length > 0 ? "secondary" : "primary"}
                        disabled={!canBuy}
                        onClick={() => setOpenId(open ? null : product.id)}
                      >
                        {open ? "Close" : "Buy as solo"}
                      </Button>
                    )}
              </div>

              {open && (
                <div className="border-t border-border pt-3">
                  <p className="mb-3 text-sm text-muted">
                    Plans for you as an individual. Teams buy seats from their organization&apos;s settings.
                  </p>
                  <div className="mb-3">
                    <CouponField
                      applied={coupon?.code ?? null}
                      description={coupon?.description}
                      onApply={async (code) => {
                        const plans = await api.get<{ plans: Plan[] }>(`/plans?product=${product.slug}&scope=personal`);
                        const paid = plans.plans.find((p) => p.price_cents > 0);
                        if (!paid) throw new ApiError(422, "No plan to apply it to.", {});
                        const c = await checkCoupon(code, paid.id);
                        setCoupon({ code: c.code, description: c.description });
                      }}
                      onRemove={() => setCoupon(null)}
                    />
                  </div>
                  <PlanPicker
                    productSlug={product.slug}
                    scope="personal"
                    subscription={product.entitled ? product.subscription : null}
                    onSelect={select}
                    switchingPlanId={switchingPlanId}
                  />
                </div>
              )}
            </Card>
          );
        })}
      </div>
    </div>
  );
}
