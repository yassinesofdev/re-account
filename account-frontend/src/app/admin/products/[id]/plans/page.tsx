"use client";

import Link from "next/link";
import { useParams } from "next/navigation";
import { useCallback, useEffect, useState, type FormEvent } from "react";
import { StripeSyncBadge, describeSummary, stripeSyncErrorMessage } from "@/components/StripeSync";
import { Banner, Button, Card, Field, Input } from "@/components/ui";
import { api, ApiError } from "@/lib/api";
import { formatMoney, formatPlanPrice, setBillingCurrency } from "@/lib/billing";
import { bandLabel, seatBreakdown, seatTotal, type SeatBand } from "@/lib/seatPricing";
import type { Plan, PlanScope, Product } from "@/lib/types";

function slugify(value: string) {
  return value
    .toLowerCase()
    .trim()
    .replace(/[^a-z0-9]+/g, "-")
    .replace(/(^-|-$)/g, "");
}

/** One editable seat band (amounts in currency units as typed; "" = none). */
type BandRow = { upTo: string; flat: string; unit: string };

type FormState = {
  name: string;
  slug: string;
  scope: PlanScope;
  priceDollars: string;
  /** Org plans: graduated seat bands (the last one is open-ended). */
  bands: BandRow[];
  minSeats: string;
  billingPeriod: string;
  stripePriceId: string;
};

const toCents = (v: string) => Math.round(Number(v || "0") * 100);
const fromCents = (c: number | null) => (c ? (c / 100).toString() : "");

function formBands(form: FormState): SeatBand[] {
  return form.bands.map((b, i) => ({
    up_to: i === form.bands.length - 1 ? null : b.upTo === "" ? null : Math.round(Number(b.upTo)),
    flat_cents: b.flat === "" ? null : toCents(b.flat),
    unit_cents: b.unit === "" ? null : toCents(b.unit),
  }));
}

function isPaidForm(form: FormState) {
  if (form.scope === "organization") return formBands(form).some((b) => (b.flat_cents ?? 0) > 0 || (b.unit_cents ?? 0) > 0);
  return Number(form.priceDollars || "0") > 0;
}

const emptyForm: FormState = {
  name: "",
  slug: "",
  scope: "personal",
  priceDollars: "0",
  bands: [{ upTo: "", flat: "", unit: "" }],
  minSeats: "2",
  billingPeriod: "",
  stripePriceId: "",
};

function planToForm(plan: Plan): FormState {
  const bands = plan.price_bands?.length ? plan.price_bands : null;
  return {
    name: plan.name,
    slug: plan.slug,
    scope: plan.scope,
    priceDollars: (plan.price_cents / 100).toString(),
    bands: bands
      ? bands.map((b) => ({ upTo: b.up_to?.toString() ?? "", flat: fromCents(b.flat_cents), unit: fromCents(b.unit_cents) }))
      : emptyForm.bands,
    minSeats: String(plan.min_seats ?? 2),
    billingPeriod: plan.billing_period ?? "",
    stripePriceId: plan.stripe_price_id ?? "",
  };
}

const amountInput =
  "w-full rounded-lg border border-border bg-surface px-2 py-1.5 text-sm text-foreground tabular-nums focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent";

/** Band editor: From (auto) · To · Flat · Per seat, plus a live total for N seats. */
function SeatBandsEditor({
  form,
  setForm,
  error,
  currency,
}: {
  form: FormState;
  setForm: (update: (f: FormState) => FormState) => void;
  error: ApiError | null;
  currency: string;
}) {
  const bands = formBands(form);
  const minSeats = Math.max(1, Number(form.minSeats) || 1);
  const [seats, setSeats] = useState(5);
  const lines = seatBreakdown(bands, seats);
  const period = form.billingPeriod || "period";

  function setBand(i: number, patch: Partial<BandRow>) {
    setForm((f) => ({ ...f, bands: f.bands.map((b, j) => (j === i ? { ...b, ...patch } : b)) }));
  }

  let from = 1;
  const rows = form.bands.map((b, i) => {
    const row = { ...b, from, last: i === form.bands.length - 1 };
    const up = Number(b.upTo);
    if (!row.last && b.upTo !== "" && Number.isFinite(up)) from = up + 1;
    return row;
  });

  const fieldErr = (i: number, key: string) => error?.fieldError(`price_bands.${i}.${key}`);

  return (
    <div className="space-y-3">
      <div>
        <p className="text-sm font-medium text-foreground">Seat bands ({currency.toUpperCase()})</p>
        <p className="mt-0.5 text-xs text-muted">
          Each band adds to the ones before it: its flat amount once, plus the per-seat amount for every seat inside it.
        </p>
      </div>

      <div className="overflow-x-auto">
        <table className="w-full min-w-[420px] text-sm">
          <thead className="text-left text-xs text-muted">
            <tr>
              <th className="pb-1 pr-2 font-medium">From</th>
              <th className="pb-1 pr-2 font-medium">To</th>
              <th className="pb-1 pr-2 font-medium">Flat</th>
              <th className="pb-1 pr-2 font-medium">Per seat</th>
              <th className="pb-1" />
            </tr>
          </thead>
          <tbody>
            {rows.map((row, i) => (
              <tr key={i} className="align-top">
                <td className="py-1 pr-2 pt-2.5 tabular-nums text-muted">{row.from}</td>
                <td className="py-1 pr-2">
                  {row.last ? (
                    <span className="block pt-1.5 text-muted">and up</span>
                  ) : (
                    <input
                      aria-label={`Band ${i + 1} last seat`}
                      type="number"
                      min={row.from}
                      step={1}
                      value={row.upTo}
                      onChange={(e) => setBand(i, { upTo: e.target.value })}
                      className={amountInput}
                    />
                  )}
                  {fieldErr(i, "up_to") && <p className="mt-1 text-xs text-danger">{fieldErr(i, "up_to")}</p>}
                </td>
                <td className="py-1 pr-2">
                  <input
                    aria-label={`Band ${i + 1} flat amount`}
                    type="number"
                    min={0}
                    step="0.01"
                    placeholder="—"
                    value={row.flat}
                    onChange={(e) => setBand(i, { flat: e.target.value })}
                    className={amountInput}
                  />
                  {fieldErr(i, "flat_cents") && <p className="mt-1 text-xs text-danger">{fieldErr(i, "flat_cents")}</p>}
                </td>
                <td className="py-1 pr-2">
                  <input
                    aria-label={`Band ${i + 1} per-seat amount`}
                    type="number"
                    min={0}
                    step="0.01"
                    placeholder="—"
                    value={row.unit}
                    onChange={(e) => setBand(i, { unit: e.target.value })}
                    className={amountInput}
                  />
                  {fieldErr(i, "unit_cents") && <p className="mt-1 text-xs text-danger">{fieldErr(i, "unit_cents")}</p>}
                </td>
                <td className="py-1 pt-2 text-right">
                  {form.bands.length > 1 && (
                    <button
                      type="button"
                      aria-label={`Remove band ${i + 1}`}
                      onClick={() => setForm((f) => ({ ...f, bands: f.bands.filter((_, j) => j !== i) }))}
                      className="text-xs text-muted hover:text-danger"
                    >
                      Remove
                    </button>
                  )}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      {error?.fieldError("price_bands") && <p className="text-xs text-danger">{error.fieldError("price_bands")}</p>}

      <button
        type="button"
        onClick={() =>
          setForm((f) => {
            // Close the current last band one seat after the previous one, then add a new open band.
            const prev = f.bands.length > 1 ? Number(f.bands[f.bands.length - 2].upTo) || 0 : 0;
            const closed = f.bands.map((b, j) => (j === f.bands.length - 1 && b.upTo === "" ? { ...b, upTo: String(prev + 1) } : b));
            return { ...f, bands: [...closed, { upTo: "", flat: "", unit: "" }] };
          })
        }
        className="rounded-full border border-border px-3 py-1 text-xs font-medium text-foreground hover:bg-surface-hover"
      >
        Add band
      </button>

      <div className="rounded-xl border border-border px-4 py-3">
        <div className="flex flex-wrap items-center gap-3">
          <label htmlFor="pl-preview-seats" className="text-sm text-muted">
            Preview
          </label>
          <input
            id="pl-preview-seats"
            type="number"
            min={1}
            value={seats}
            onChange={(e) => setSeats(Math.max(1, Math.round(Number(e.target.value) || 1)))}
            className="w-20 rounded-lg border border-border bg-surface px-2 py-1 text-sm text-foreground tabular-nums"
          />
          <span className="text-sm text-muted">seats =</span>
          <span className="text-lg font-semibold text-foreground tabular-nums">
            {formatMoney(seatTotal(bands, seats), currency)}
            <span className="text-sm font-normal text-muted"> / {period}</span>
          </span>
        </div>
        {lines.length > 0 && (
          <p className="mt-1 text-xs text-muted tabular-nums">
            {lines.map((l) => `Seats ${bandLabel(l.from, l.from + l.seats - 1)}: ${formatMoney(l.amount_cents, currency)}`).join(" · ")}
          </p>
        )}
        <p className="mt-2 text-xs text-muted tabular-nums">
          {Array.from({ length: 10 }, (_, k) => k + 1)
            .filter((n) => n >= minSeats)
            .map((n) => `${n}: ${formatMoney(seatTotal(bands, n), currency)}`)
            .join(" · ")}
        </p>
      </div>
    </div>
  );
}

function PlanForm({
  initial,
  submitLabel,
  currency,
  onCancel,
  onSubmit,
}: {
  initial: FormState;
  currency: string;
  submitLabel: string;
  onCancel: () => void;
  onSubmit: (form: FormState) => Promise<void>;
}) {
  const [form, setForm] = useState(initial);
  const [slugEdited, setSlugEdited] = useState(Boolean(initial.slug));
  const [error, setError] = useState<ApiError | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const paid = isPaidForm(form);
  const priceIdChanged = Boolean(initial.stripePriceId) && form.stripePriceId.trim() !== initial.stripePriceId;

  async function handleSubmit(e: FormEvent) {
    e.preventDefault();
    setError(null);
    setSubmitting(true);

    try {
      await onSubmit(form);
    } catch (err) {
      if (err instanceof ApiError) setError(err);
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <Card>
      <form className="space-y-4" onSubmit={handleSubmit}>
        {error && !Object.keys(error.errors).length && <Banner>{error.message}</Banner>}

        <Field label="Plan name" htmlFor="pl-name" error={error?.fieldError("name")}>
          <Input
            id="pl-name"
            required
            value={form.name}
            onChange={(e) => {
              const name = e.target.value;
              setForm((f) => ({ ...f, name, slug: slugEdited ? f.slug : slugify(name) }));
            }}
          />
        </Field>

        <Field label="Slug" htmlFor="pl-slug" error={error?.fieldError("slug")}>
          <Input
            id="pl-slug"
            required
            value={form.slug}
            onChange={(e) => {
              setSlugEdited(true);
              setForm((f) => ({ ...f, slug: slugify(e.target.value) }));
            }}
          />
        </Field>

        <Field label="Scope" htmlFor="pl-scope" error={error?.fieldError("scope")}>
          <select
            id="pl-scope"
            value={form.scope}
            onChange={(e) => setForm((f) => ({ ...f, scope: e.target.value as PlanScope }))}
            className="w-full rounded-lg border border-border bg-surface px-3 py-2 text-sm text-foreground focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent"
          >
            <option value="personal">Personal</option>
            <option value="organization">Organization</option>
          </select>
        </Field>

        {form.scope === "organization" ? (
          <>
            <Field label="Minimum seats" htmlFor="pl-min-seats" error={error?.fieldError("min_seats")}>
              <Input
                id="pl-min-seats"
                type="number"
                min={1}
                step={1}
                value={form.minSeats}
                onChange={(e) => setForm((f) => ({ ...f, minSeats: e.target.value }))}
              />
              <p className="mt-1.5 text-xs text-muted">Fewest seats an organization can buy on this plan.</p>
            </Field>
            <SeatBandsEditor form={form} setForm={setForm} error={error} currency={currency} />
          </>
        ) : (
          <Field label={`Price (${currency.toUpperCase()})`} htmlFor="pl-price" error={error?.fieldError("price_cents")}>
            <Input
              id="pl-price"
              type="number"
              min={0}
              step="0.01"
              value={form.priceDollars}
              onChange={(e) => setForm((f) => ({ ...f, priceDollars: e.target.value }))}
            />
          </Field>
        )}

        <Field label="Billing period" htmlFor="pl-period" error={error?.fieldError("billing_period")}>
          <select
            id="pl-period"
            required={paid}
            value={form.billingPeriod}
            onChange={(e) => setForm((f) => ({ ...f, billingPeriod: e.target.value }))}
            className="w-full rounded-lg border border-border bg-surface px-3 py-2 text-sm text-foreground focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent"
          >
            <option value="">{paid ? "Select a period" : "None (free)"}</option>
            {/* Org plans are prepaid per quarter or year; monthly stays only for existing plans. */}
            {(form.scope !== "organization" || initial.billingPeriod === "month") && <option value="month">Monthly</option>}
            <option value="quarter">Quarterly</option>
            <option value="year">Yearly</option>
          </select>
          {form.scope === "organization" && (
            <p className="mt-1.5 text-xs text-muted">
              Organizations pay by seat bands, prepaid per quarter or year. All products of an organization share one
              billing date, so its plans should use the same period.
            </p>
          )}
        </Field>

        {paid && (
          <Field label="Stripe Price ID" htmlFor="pl-stripe-price" error={error?.fieldError("stripe_price_id")}>
            <Input
              id="pl-stripe-price"
              placeholder="price_…"
              pattern="price_.+"
              value={form.stripePriceId}
              onChange={(e) => setForm((f) => ({ ...f, stripePriceId: e.target.value }))}
            />
            <p className="mt-1.5 text-xs text-muted">
              Optional. Leave blank and use &ldquo;Sync&rdquo; to create the Stripe Product and Price, or paste an
              existing Price ID (price_…) matching the price, currency and billing period.
            </p>
            {priceIdChanged && (
              <p className="mt-1 text-xs text-danger">Existing subscribers stay on their current Stripe price.</p>
            )}
            {form.scope === "organization" && (
              <p className="mt-1 text-xs text-muted">
                Changing bands, the period or the currency makes the plan &ldquo;Out of sync&rdquo;; Sync then creates a new
                Stripe Price and archives the old one. Current subscribers keep their price.
              </p>
            )}
          </Field>
        )}

        <div className="flex gap-2">
          <Button type="submit" loading={submitting}>
            {submitLabel}
          </Button>
          <Button type="button" variant="ghost" onClick={onCancel}>
            Cancel
          </Button>
        </div>
      </form>
    </Card>
  );
}

export default function AdminProductPlansPage() {
  const { id } = useParams<{ id: string }>();
  const [product, setProduct] = useState<Product | null>(null);
  const [plans, setPlans] = useState<Plan[]>([]);
  const [creating, setCreating] = useState(false);
  const [editing, setEditing] = useState<Plan | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  /** Plan id being synced, or "all". */
  const [syncing, setSyncing] = useState<string | null>(null);
  const [currency, setCurrency] = useState("usd");

  const load = useCallback(async () => {
    const [{ product }, { plans }] = await Promise.all([
      api.get<{ product: Product }>(`/admin/products/${id}`),
      api.get<{ plans: Plan[] }>(`/admin/products/${id}/plans`),
    ]);
    setProduct(product);
    setPlans(plans);
    if (plans[0]?.currency) {
      setCurrency(plans[0].currency);
      setBillingCurrency(plans[0].currency);
    }
  }, [id]);

  useEffect(() => {
    load();
  }, [load]);

  function payload(form: FormState) {
    const paid = isPaidForm(form);
    return {
      product_id: id,
      name: form.name,
      slug: form.slug,
      scope: form.scope,
      ...(form.scope === "organization"
        ? { price_bands: formBands(form), min_seats: Math.max(1, Math.round(Number(form.minSeats) || 1)) }
        : { price_cents: Math.round(Number(form.priceDollars || "0") * 100) }),
      billing_period: form.billingPeriod || null,
      stripe_price_id: paid ? form.stripePriceId.trim() || null : null,
    };
  }

  async function createPlan(form: FormState) {
    await api.post("/admin/plans", payload(form));
    setCreating(false);
    await load();
  }

  async function updatePlan(plan: Plan, form: FormState) {
    await api.put(`/admin/plans/${plan.id}`, payload(form));
    setEditing(null);
    await load();
  }

  async function toggleActive(plan: Plan) {
    try {
      await api.put(`/admin/plans/${plan.id}`, { is_active: !plan.is_active });
      await load();
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Could not update plan.");
    }
  }

  async function syncPlan(plan: Plan) {
    setError(null);
    setNotice(null);
    setSyncing(plan.id);
    try {
      await api.post<{ plan: Plan }>(`/admin/plans/${plan.id}/stripe-sync`);
      setNotice(`"${plan.name}" is in sync with Stripe.`);
      await load();
    } catch (err) {
      setError(stripeSyncErrorMessage(err));
    } finally {
      setSyncing(null);
    }
  }

  async function syncAll() {
    setError(null);
    setNotice(null);
    setSyncing("all");
    try {
      await api.post<{ plans: Plan[] }>(`/admin/products/${id}/stripe-sync`);
      setNotice("All active paid plans are in sync with Stripe.");
      await load();
    } catch (err) {
      setError(stripeSyncErrorMessage(err));
      await load();
    } finally {
      setSyncing(null);
    }
  }

  async function deletePlan(plan: Plan) {
    if (!confirm(`Delete "${plan.name}"? This cannot be undone.`)) return;
    setError(null);
    try {
      await api.delete(`/admin/plans/${plan.id}`);
      await load();
    } catch (err) {
      if (err instanceof ApiError && err.code === "plan_has_paid_subscribers") {
        setError(err.message || `"${plan.name}" has paying subscribers and can't be deleted. Deactivate it instead.`);
        return;
      }
      setError(err instanceof ApiError ? err.message : "Could not delete plan.");
    }
  }

  return (
    <div>
      <Link href="/admin/products" className="mb-2 inline-block text-sm text-muted hover:text-foreground">
        ← Products
      </Link>

      <div className="mb-6 flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-xl font-semibold text-foreground">{product ? `${product.name} plans` : "Plans"}</h1>
          {product && <p className="mt-1 text-sm text-muted">{describeSummary(product.stripe_sync_summary)}</p>}
        </div>
        <div className="flex gap-2">
          {product?.stripe_sync_summary?.status === "needs_sync" && (
            <Button variant="secondary" loading={syncing === "all"} disabled={syncing !== null} onClick={syncAll}>
              Sync all with Stripe
            </Button>
          )}
          {!creating && !editing && <Button onClick={() => setCreating(true)}>New plan</Button>}
        </div>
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

      {creating && (
        <div className="mb-6">
          <PlanForm initial={emptyForm} currency={currency} submitLabel="Create plan" onCancel={() => setCreating(false)} onSubmit={createPlan} />
        </div>
      )}

      {editing && (
        <div className="mb-6">
          <PlanForm
            initial={planToForm(editing)}
            currency={currency}
            submitLabel="Save changes"
            onCancel={() => setEditing(null)}
            onSubmit={(form) => updatePlan(editing, form)}
          />
        </div>
      )}

      <Card className="p-0 overflow-hidden">
        <table className="w-full text-sm">
          <thead className="border-b border-border text-left text-muted">
            <tr>
              <th className="px-4 py-2 font-medium">Name</th>
              <th className="px-4 py-2 font-medium">Scope</th>
              <th className="px-4 py-2 font-medium">Price</th>
              <th className="px-4 py-2 font-medium">Stripe</th>
              <th className="px-4 py-2 font-medium">Status</th>
              <th className="px-4 py-2" />
            </tr>
          </thead>
          <tbody>
            {plans.map((plan) => (
              <tr key={plan.id} className="border-b border-border last:border-0">
                <td className="px-4 py-3 text-foreground">{plan.name}</td>
                <td className="px-4 py-3 text-muted capitalize">{plan.scope}</td>
                <td className="px-4 py-3 text-muted tabular-nums">
                  {formatPlanPrice(plan)}
                  {plan.scope === "organization" && (plan.price_bands?.length ?? 0) > 1 && (
                    <span className="block text-xs">{plan.price_bands!.length} seat bands · min {plan.min_seats}</span>
                  )}
                </td>
                <td className="px-4 py-3">
                  <div className="flex items-center gap-2">
                    <StripeSyncBadge status={plan.stripe_sync_status} title={plan.stripe_price_id ?? undefined} />
                    {(plan.stripe_sync_status === "not_synced" || plan.stripe_sync_status === "out_of_sync") && (
                      <button
                        onClick={() => syncPlan(plan)}
                        disabled={syncing !== null}
                        className="text-xs text-accent hover:underline disabled:opacity-50"
                      >
                        {syncing === plan.id ? "Syncing…" : "Sync"}
                      </button>
                    )}
                  </div>
                </td>
                <td className="px-4 py-3">
                  <button
                    onClick={() => toggleActive(plan)}
                    className={`rounded-full px-2 py-0.5 text-xs ${
                      plan.is_active ? "bg-emerald-500/10 text-emerald-400" : "bg-muted/20 text-muted"
                    }`}
                  >
                    {plan.is_active ? "Active" : "Inactive"}
                  </button>
                </td>
                <td className="px-4 py-3 text-right">
                  <div className="flex justify-end gap-3">
                    <button onClick={() => setEditing(plan)} className="text-xs text-muted hover:text-foreground">
                      Edit
                    </button>
                    <button onClick={() => deletePlan(plan)} className="text-xs text-danger hover:underline">
                      Delete
                    </button>
                  </div>
                </td>
              </tr>
            ))}
            {plans.length === 0 && (
              <tr>
                <td colSpan={7} className="px-4 py-6 text-center text-muted">
                  No plans yet for this product.
                </td>
              </tr>
            )}
          </tbody>
        </table>
      </Card>
    </div>
  );
}
