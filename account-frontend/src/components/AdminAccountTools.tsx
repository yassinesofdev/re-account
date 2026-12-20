"use client";

import { useEffect, useState } from "react";
import { api, ApiError } from "@/lib/api";
import type { AccountLabel, Coupon, Product } from "@/lib/types";
import { Button } from "./ui";

export const LABELS: { value: AccountLabel; label: string }[] = [
  { value: "partner", label: "Partner" },
  { value: "demo", label: "Demo" },
];

const pill = "rounded-full border border-border bg-surface px-2.5 py-1 text-xs text-foreground focus:border-accent focus:outline-none";

/** Label filter for Admin lists: All / Partner / Demo / No label. */
export function LabelFilter({ value, onChange }: { value: string; onChange: (v: string) => void }) {
  return (
    <select aria-label="Filter by label" value={value} onChange={(e) => onChange(e.target.value)} className={pill}>
      <option value="">All labels</option>
      {LABELS.map((l) => (
        <option key={l.value} value={l.value}>
          {l.label}
        </option>
      ))}
      <option value="none">No label</option>
    </select>
  );
}

/** Inline Partner / Demo label (PUT admin/{users|orgs}/{id}/label). */
export function LabelSelect({ path, value, onSaved }: { path: string; value: AccountLabel | null | undefined; onSaved: (v: AccountLabel | null) => void }) {
  const [busy, setBusy] = useState(false);
  return (
    <select
      aria-label="Label"
      disabled={busy}
      value={value ?? ""}
      onChange={async (e) => {
        const label = (e.target.value || null) as AccountLabel | null;
        setBusy(true);
        try {
          await api.put(`${path}/label`, { label });
          onSaved(label);
        } finally {
          setBusy(false);
        }
      }}
      className={pill}
    >
      <option value="">—</option>
      {LABELS.map((l) => (
        <option key={l.value} value={l.value}>
          {l.label}
        </option>
      ))}
    </select>
  );
}

let couponCache: Promise<Coupon[]> | null = null;
let productCache: Promise<Product[]> | null = null;

/**
 * "Apply coupon" for an existing paid subscription (POST admin/{users|orgs}/{id}/coupon).
 * Only subscription coupons are offered; the backend syncs it to Stripe first.
 */
export function ApplyCoupon({ path, onDone }: { path: string; onDone: (message: string) => void }) {
  const [open, setOpen] = useState(false);
  const [coupons, setCoupons] = useState<Coupon[]>([]);
  const [products, setProducts] = useState<Product[]>([]);
  const [couponId, setCouponId] = useState("");
  const [productId, setProductId] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    if (!open) return;
    couponCache ??= api.get<{ coupons: Coupon[] }>("/admin/coupons").then((r) => r.coupons);
    productCache ??= api.get<{ products: Product[] }>("/admin/products").then((r) => r.products);
    couponCache.then((c) => setCoupons(c.filter((x) => x.is_active && x.applies_to !== "credits")));
    productCache.then((p) => {
      const list = p.filter((x) => !x.super_admin_only);
      setProducts(list);
      setProductId((v) => v || list[0]?.id || "");
    });
  }, [open]);

  if (!open) {
    return (
      <Button variant="ghost" className="whitespace-nowrap" onClick={() => setOpen(true)}>
        Apply coupon
      </Button>
    );
  }

  async function apply() {
    setBusy(true);
    setError(null);
    try {
      await api.post(`${path}/coupon`, { coupon_id: couponId, product_id: productId });
      const c = coupons.find((x) => x.id === couponId);
      setOpen(false);
      onDone(`${c?.code ?? "Coupon"} applied; it shows on the next invoice.`);
    } catch (e) {
      setError(e instanceof ApiError ? (Object.values(e.errors)[0]?.[0] ?? e.message) : "Could not apply the coupon.");
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="flex flex-col items-end gap-1">
      <div className="flex flex-wrap justify-end gap-2">
        <select aria-label="Coupon" value={couponId} onChange={(e) => setCouponId(e.target.value)} className={pill}>
          <option value="">Coupon…</option>
          {coupons.map((c) => (
            <option key={c.id} value={c.id}>
              {c.code}
            </option>
          ))}
        </select>
        {products.length > 1 && (
          <select aria-label="Product" value={productId} onChange={(e) => setProductId(e.target.value)} className={pill}>
            {products.map((p) => (
              <option key={p.id} value={p.id}>
                {p.name}
              </option>
            ))}
          </select>
        )}
        <Button variant="secondary" disabled={!couponId || busy} loading={busy} onClick={apply}>
          Apply
        </Button>
        <Button variant="ghost" onClick={() => setOpen(false)}>
          Cancel
        </Button>
      </div>
      {error && <p className="max-w-xs text-right text-xs text-danger">{error}</p>}
    </div>
  );
}
