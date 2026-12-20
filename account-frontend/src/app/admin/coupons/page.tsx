"use client";

import { useCallback, useEffect, useState, type FormEvent } from "react";
import { StripeSyncBadge, stripeSyncErrorMessage } from "@/components/StripeSync";
import { Banner, Button, Card, Field, Input } from "@/components/ui";
import { api, ApiError } from "@/lib/api";
import { formatDate, formatMoney, formatPlanPrice, setBillingCurrency } from "@/lib/billing";
import type { Coupon, Plan, Product } from "@/lib/types";

type Pack = { index: number; credits: number };

type Form = {
  code: string;
  name: string;
  note: string;
  kind: "percent" | "amount";
  value: string;
  duration: Coupon["duration"];
  months: string;
  applies_to: Coupon["applies_to"];
  scope: Coupon["scope"];
  product_ids: string[];
  plan_ids: string[];
  credit_packs: number[];
  max_redemptions: string;
  expires_at: string;
  is_active: boolean;
  require_card: boolean;
};

const empty: Form = {
  code: "",
  name: "",
  note: "",
  kind: "percent",
  value: "",
  duration: "once",
  months: "3",
  applies_to: "subscriptions",
  scope: "all",
  product_ids: [],
  plan_ids: [],
  credit_packs: [],
  max_redemptions: "",
  expires_at: "",
  is_active: true,
  require_card: true,
};

function toForm(c: Coupon): Form {
  return {
    code: c.code,
    name: c.name,
    note: c.note ?? "",
    kind: c.percent_off !== null ? "percent" : "amount",
    value: c.percent_off !== null ? String(c.percent_off) : String((c.amount_off_cents ?? 0) / 100),
    duration: c.duration,
    months: String(c.duration_in_months ?? 3),
    applies_to: c.applies_to,
    scope: c.scope,
    product_ids: c.product_ids ?? [],
    plan_ids: c.plan_ids ?? [],
    credit_packs: c.credit_packs ?? [],
    max_redemptions: c.max_redemptions ? String(c.max_redemptions) : "",
    expires_at: c.expires_at ? c.expires_at.slice(0, 10) : "",
    is_active: c.is_active,
    require_card: c.require_card,
  };
}

function payload(f: Form, isNew: boolean) {
  const subs = f.applies_to !== "credits";
  const credits = f.applies_to !== "subscriptions";
  return {
    code: f.code.trim(),
    name: f.name.trim(),
    note: f.note.trim() || null,
    percent_off: f.kind === "percent" ? Number(f.value) : null,
    amount_off_cents: f.kind === "amount" ? Math.round(Number(f.value) * 100) : null,
    duration: f.duration,
    duration_in_months: f.duration === "repeating" ? Number(f.months) : null,
    applies_to: f.applies_to,
    scope: f.scope,
    product_ids: subs ? f.product_ids : [],
    plan_ids: subs ? f.plan_ids : [],
    credit_packs: credits ? f.credit_packs : [],
    max_redemptions: f.max_redemptions ? Number(f.max_redemptions) : null,
    expires_at: f.expires_at ? `${f.expires_at}T23:59:59Z` : null,
    is_active: f.is_active,
    // New coupons get the owner's default (card for once/repeating) unless 100% and changed here.
    ...(isNew && !(f.kind === "percent" && Number(f.value) >= 100) ? {} : { require_card: f.require_card }),
  };
}

function describeCoupon(c: Coupon): string {
  const off = c.percent_off !== null ? `${c.percent_off}% off` : `${formatMoney(c.amount_off_cents ?? 0, c.currency ?? undefined)} off`;
  const dur = c.duration === "once" ? "first payment" : c.duration === "repeating" ? `${c.duration_in_months} months` : "forever";
  return `${off} · ${dur}`;
}

const APPLIES: { value: Coupon["applies_to"]; label: string }[] = [
  { value: "subscriptions", label: "Subscriptions" },
  { value: "credits", label: "Credit packs" },
  { value: "both", label: "Both" },
];

const selectClass =
  "w-full rounded-lg border border-border bg-surface px-3 py-2 text-sm text-foreground focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent";

function Checks<T extends string | number>({
  items,
  value,
  onChange,
  empty: emptyLabel,
}: {
  items: { id: T; label: string }[];
  value: T[];
  onChange: (v: T[]) => void;
  empty: string;
}) {
  return (
    <div className="flex flex-wrap gap-2">
      {items.map((it) => {
        const on = value.includes(it.id);
        return (
          <button
            key={String(it.id)}
            type="button"
            onClick={() => onChange(on ? value.filter((v) => v !== it.id) : [...value, it.id])}
            className={`rounded-full border px-3 py-1 text-xs transition-colors ${
              on ? "border-foreground bg-foreground text-background" : "border-border text-muted hover:text-foreground"
            }`}
          >
            {it.label}
          </button>
        );
      })}
      <span className="self-center text-xs text-muted">{value.length === 0 ? emptyLabel : ""}</span>
    </div>
  );
}

function CouponForm({
  initial,
  isNew,
  products,
  plans,
  packs,
  onCancel,
  onSaved,
  id,
}: {
  initial: Form;
  isNew: boolean;
  products: Product[];
  plans: Plan[];
  packs: Pack[];
  onCancel: () => void;
  onSaved: () => void;
  id?: string;
}) {
  const [f, setF] = useState(initial);
  const [error, setError] = useState<ApiError | null>(null);
  const [saving, setSaving] = useState(false);
  const set = (patch: Partial<Form>) => setF((x) => ({ ...x, ...patch }));
  const full = f.kind === "percent" && Number(f.value) >= 100;
  const subs = f.applies_to !== "credits";
  const credits = f.applies_to !== "subscriptions";
  const scopedPlans = plans.filter(
    (p) => p.price_cents > 0 && (f.scope === "all" || p.scope === f.scope) && (f.product_ids.length === 0 || f.product_ids.includes(p.product_id)),
  );

  async function submit(e: FormEvent) {
    e.preventDefault();
    setSaving(true);
    setError(null);
    try {
      if (isNew) await api.post("/admin/coupons", payload(f, true));
      else await api.put(`/admin/coupons/${id}`, payload(f, false));
      onSaved();
    } catch (err) {
      setError(err instanceof ApiError ? err : new ApiError(0, "Could not save the coupon.", {}));
    } finally {
      setSaving(false);
    }
  }

  return (
    <Card>
      <form className="space-y-4" onSubmit={submit}>
        {error && !Object.keys(error.errors).length && <Banner>{error.message}</Banner>}
        <div className="grid gap-4 sm:grid-cols-2">
          <Field label="Code (what customers type)" htmlFor="cp-code" error={error?.fieldError("code")}>
            <Input id="cp-code" required value={f.code} onChange={(e) => set({ code: e.target.value.toUpperCase().replace(/[^A-Z0-9_-]/g, "") })} />
          </Field>
          <Field label="Name" htmlFor="cp-name" error={error?.fieldError("name")}>
            <Input id="cp-name" required value={f.name} onChange={(e) => set({ name: e.target.value })} />
          </Field>
        </div>

        <div className="grid gap-4 sm:grid-cols-3">
          <Field label="Discount" htmlFor="cp-kind">
            <select id="cp-kind" value={f.kind} onChange={(e) => set({ kind: e.target.value as Form["kind"] })} className={selectClass}>
              <option value="percent">Percent off</option>
              <option value="amount">Amount off</option>
            </select>
          </Field>
          <Field
            label={f.kind === "percent" ? "Percent" : "Amount"}
            htmlFor="cp-value"
            error={error?.fieldError(f.kind === "percent" ? "percent_off" : "amount_off_cents")}
          >
            <Input id="cp-value" type="number" min={0} step="0.01" max={f.kind === "percent" ? 100 : undefined} required value={f.value} onChange={(e) => set({ value: e.target.value })} />
          </Field>
          <Field label="Duration" htmlFor="cp-duration" error={error?.fieldError("duration_in_months")}>
            <div className="flex gap-2">
              <select
                id="cp-duration"
                value={f.duration}
                onChange={(e) => {
                  const duration = e.target.value as Form["duration"];
                  set({ duration, ...(isNew ? { require_card: duration !== "forever" } : {}) });
                }}
                className={selectClass}
              >
                <option value="once">First payment</option>
                <option value="repeating">Several months</option>
                <option value="forever">Forever</option>
              </select>
              {f.duration === "repeating" && (
                <Input aria-label="Months" type="number" min={1} className="w-20" value={f.months} onChange={(e) => set({ months: e.target.value })} />
              )}
            </div>
          </Field>
        </div>

        <Field label="Applies to" htmlFor="cp-applies">
          <div id="cp-applies" className="inline-flex rounded-full border border-border p-0.5" role="radiogroup">
            {APPLIES.map((a) => (
              <button
                key={a.value}
                type="button"
                role="radio"
                aria-checked={f.applies_to === a.value}
                onClick={() => set({ applies_to: a.value })}
                className={`rounded-full px-3 py-1 text-sm transition-colors ${
                  f.applies_to === a.value ? "bg-foreground text-background" : "text-muted hover:text-foreground"
                }`}
              >
                {a.label}
              </button>
            ))}
          </div>
          <p className="mt-1.5 text-xs text-muted">
            {f.applies_to === "credits"
              ? "Credit packs are discounted by us at checkout; nothing is created in Stripe."
              : "Subscriptions use a Stripe coupon (Sync). Credit packs are discounted by us."}
          </p>
        </Field>

        <Field label="Who can use it" htmlFor="cp-scope">
          <select id="cp-scope" value={f.scope} onChange={(e) => set({ scope: e.target.value as Form["scope"] })} className={selectClass}>
            <option value="all">Everyone</option>
            <option value="personal">Solo users (personal)</option>
            <option value="organization">Organizations</option>
          </select>
        </Field>

        {subs && (
          <>
            <Field label="Products" htmlFor="cp-products">
              <Checks items={products.map((p) => ({ id: p.id, label: p.name }))} value={f.product_ids} onChange={(v) => set({ product_ids: v })} empty="All products" />
            </Field>
            <Field label="Plans" htmlFor="cp-plans">
              <Checks items={scopedPlans.map((p) => ({ id: p.id, label: `${p.name} · ${formatPlanPrice(p)}` }))} value={f.plan_ids} onChange={(v) => set({ plan_ids: v })} empty="All plans" />
            </Field>
          </>
        )}
        {credits && (
          <Field label="Credit packs" htmlFor="cp-packs">
            <Checks items={packs.map((p) => ({ id: p.credits, label: `${p.credits.toLocaleString()} credits` }))} value={f.credit_packs} onChange={(v) => set({ credit_packs: v })} empty="All packs" />
          </Field>
        )}

        <div className="grid gap-4 sm:grid-cols-2">
          <Field label="Max uses (blank = unlimited)" htmlFor="cp-max" error={error?.fieldError("max_redemptions")}>
            <Input id="cp-max" type="number" min={1} value={f.max_redemptions} onChange={(e) => set({ max_redemptions: e.target.value })} />
          </Field>
          <Field label="Expires (blank = never)" htmlFor="cp-exp" error={error?.fieldError("expires_at")}>
            <Input id="cp-exp" type="date" value={f.expires_at} onChange={(e) => set({ expires_at: e.target.value })} />
          </Field>
        </div>

        <Field label="Internal note" htmlFor="cp-note">
          <Input id="cp-note" value={f.note} onChange={(e) => set({ note: e.target.value })} placeholder="Who it's for, deal terms…" />
        </Field>

        <div className="flex flex-wrap gap-6 text-sm text-foreground">
          <label className="flex items-center gap-2">
            <input type="checkbox" checked={f.is_active} onChange={(e) => set({ is_active: e.target.checked })} /> Active
          </label>
          {full && subs && (
            <label className="flex items-center gap-2">
              <input type="checkbox" checked={f.require_card} onChange={(e) => set({ require_card: e.target.checked })} /> Require a card at checkout
            </label>
          )}
        </div>
        {full && subs && !f.require_card && f.duration !== "forever" && (
          <p className="text-xs text-muted">Without a card, the first renewal after the discount ends will fail like any unpaid invoice.</p>
        )}
        {!isNew && <p className="text-xs text-muted">Changing the discount, products or plans makes a new Stripe coupon on Sync; people who already used it keep theirs.</p>}

        <div className="flex gap-2">
          <Button type="submit" loading={saving}>
            {isNew ? "Create coupon" : "Save changes"}
          </Button>
          <Button type="button" variant="ghost" onClick={onCancel}>
            Cancel
          </Button>
        </div>
      </form>
    </Card>
  );
}

export default function AdminCouponsPage() {
  const [coupons, setCoupons] = useState<Coupon[] | null>(null);
  const [products, setProducts] = useState<Product[]>([]);
  const [plans, setPlans] = useState<Plan[]>([]);
  const [packs, setPacks] = useState<Pack[]>([]);
  const [editing, setEditing] = useState<Coupon | "new" | null>(null);
  const [syncing, setSyncing] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(async () => {
    const r = await api.get<{ coupons: Coupon[] }>("/admin/coupons");
    setCoupons(r.coupons);
  }, []);

  useEffect(() => {
    load();
    api.get<{ products: Product[] }>("/admin/products").then((r) => setProducts(r.products.filter((p) => !p.super_admin_only)));
    api.get<{ plans: Plan[] }>("/admin/plans").then((r) => {
      setPlans(r.plans);
      setBillingCurrency(r.plans[0]?.currency);
    });
    api.get<{ packs: Pack[] }>("/credits/packs").then((r) => setPacks(r.packs)).catch(() => setPacks([]));
  }, [load]);

  async function sync(c: Coupon) {
    setSyncing(c.id);
    setError(null);
    setNotice(null);
    try {
      await api.post(`/admin/coupons/${c.id}/stripe-sync`);
      setNotice(`${c.code} is in sync with Stripe.`);
      await load();
    } catch (e) {
      setError(stripeSyncErrorMessage(e));
    } finally {
      setSyncing(null);
    }
  }

  return (
    <div>
      <div className="mb-6 flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-xl font-semibold text-foreground">Coupons</h1>
          <p className="mt-1 text-sm text-muted">Discount codes for plans and credit packs. Subscription coupons are pushed to Stripe with Sync.</p>
        </div>
        {!editing && <Button onClick={() => setEditing("new")}>New coupon</Button>}
      </div>

      {notice && (
        <div className="mb-4">
          <Banner variant="success">{notice}</Banner>
        </div>
      )}
      {error && (
        <div className="mb-4">
          <Banner>{error}</Banner>
        </div>
      )}

      {editing && (
        <div className="mb-6">
          <CouponForm
            key={editing === "new" ? "new" : editing.id}
            initial={editing === "new" ? empty : toForm(editing)}
            isNew={editing === "new"}
            id={editing === "new" ? undefined : editing.id}
            products={products}
            plans={plans}
            packs={packs}
            onCancel={() => setEditing(null)}
            onSaved={async () => {
              setEditing(null);
              await load();
            }}
          />
        </div>
      )}

      <Card className="overflow-x-auto p-0">
        <table className="w-full min-w-[720px] text-sm">
          <thead className="border-b border-border text-left text-muted">
            <tr>
              <th className="px-4 py-2 font-medium">Code</th>
              <th className="px-4 py-2 font-medium">Discount</th>
              <th className="px-4 py-2 font-medium">Applies to</th>
              <th className="px-4 py-2 font-medium">Used</th>
              <th className="px-4 py-2 font-medium">Expires</th>
              <th className="px-4 py-2 font-medium">Stripe</th>
              <th className="px-4 py-2 font-medium">Status</th>
              <th className="px-4 py-2" />
            </tr>
          </thead>
          <tbody>
            {coupons?.map((c) => (
              <tr key={c.id} className="border-b border-border last:border-0">
                <td className="px-4 py-3">
                  <p className="font-medium text-foreground">{c.code}</p>
                  <p className="text-xs text-muted">{c.name}</p>
                </td>
                <td className="px-4 py-3 text-muted tabular-nums">{describeCoupon(c)}</td>
                <td className="px-4 py-3 text-muted">
                  {APPLIES.find((a) => a.value === c.applies_to)?.label}
                  {c.scope !== "all" && <span className="block text-xs">{c.scope === "personal" ? "Solo users" : "Organizations"}</span>}
                </td>
                <td className="px-4 py-3 text-muted tabular-nums">
                  {c.times_redeemed}
                  {c.max_redemptions ? ` / ${c.max_redemptions}` : ""}
                </td>
                <td className="px-4 py-3 text-muted">{c.expires_at ? formatDate(c.expires_at) : "—"}</td>
                <td className="px-4 py-3">
                  <div className="flex items-center gap-2">
                    <StripeSyncBadge status={c.stripe_sync_status} title={c.stripe_coupon_id ?? undefined} />
                    {(c.stripe_sync_status === "not_synced" || c.stripe_sync_status === "out_of_sync") && (
                      <button onClick={() => sync(c)} disabled={syncing !== null} className="text-xs text-accent hover:underline disabled:opacity-50">
                        {syncing === c.id ? "Syncing…" : "Sync"}
                      </button>
                    )}
                  </div>
                </td>
                <td className="px-4 py-3">
                  <span className={`rounded-full px-2 py-0.5 text-xs ${c.is_active ? "bg-emerald-500/10 text-emerald-500" : "bg-muted/20 text-muted"}`}>
                    {c.is_active ? "Active" : "Inactive"}
                  </span>
                </td>
                <td className="px-4 py-3 text-right">
                  <button onClick={() => setEditing(c)} className="text-xs text-muted hover:text-foreground">
                    Edit
                  </button>
                </td>
              </tr>
            ))}
            {coupons && coupons.length === 0 && (
              <tr>
                <td colSpan={8} className="px-4 py-6 text-center text-muted">
                  No coupons yet.
                </td>
              </tr>
            )}
          </tbody>
        </table>
      </Card>
    </div>
  );
}
