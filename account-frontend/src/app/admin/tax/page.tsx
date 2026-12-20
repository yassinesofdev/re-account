"use client";

import { useEffect, useState, type FormEvent } from "react";
import { Banner, Button, Card, Field, Input } from "@/components/ui";
import { ApiError, api } from "@/lib/api";
import { formatMoney } from "@/lib/billing";

type VatSettings = {
  enabled: boolean;
  rate: number;
  inclusive: boolean;
  label: string;
  country: string;
  trn: string | null;
};

type TaxResponse = {
  vat: VatSettings;
  stripe_configured: boolean;
  stripe: { tax_rate_id: string | null; tax_id: string | null };
};

/** The form keeps the rate as typed. */
type VatForm = Omit<VatSettings, "rate"> & { rate: string };
const toForm = (v: VatSettings): VatForm => ({ ...v, rate: String(v.rate) });

const selectClass =
  "w-full rounded-lg border border-border bg-surface px-3 py-2 text-sm text-foreground focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent";

/**
 * Super admin → Tax: VAT on subscriptions and credit top-ups. Saved values are pushed to a
 * Stripe Tax Rate (a new one whenever the rate, label or inclusive flag changes).
 */
export default function AdminTaxPage() {
  const [data, setData] = useState<TaxResponse | null>(null);
  const [form, setForm] = useState<VatForm | null>(null);
  const [error, setError] = useState<ApiError | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    api.get<TaxResponse>("/admin/billing/tax").then((r) => {
      setData(r);
      setForm(toForm(r.vat));
    });
  }, []);

  async function save(e: FormEvent) {
    e.preventDefault();
    if (!form) return;
    setSaving(true);
    setError(null);
    setNotice(null);
    try {
      const r = await api.put<TaxResponse>("/admin/billing/tax", {
        vat_enabled: form.enabled,
        vat_rate: Number(form.rate),
        vat_inclusive: form.inclusive,
        vat_label: form.label,
        vat_country: form.country,
        vat_trn: form.trn || null,
      });
      setData(r);
      setForm(toForm(r.vat));
      setNotice(r.stripe_configured || !r.vat.enabled ? "Tax settings saved." : "Saved. Stripe isn't configured, so nothing was sent to Stripe yet.");
    } catch (err) {
      setError(err instanceof ApiError ? err : new ApiError(0, "Could not save tax settings."));
    } finally {
      setSaving(false);
    }
  }

  if (!form || !data) return <p className="text-sm text-muted">Loading…</p>;

  const rate = Number(form.rate) || 0;
  const example = 100000;
  const tax = form.inclusive ? Math.round((example * rate) / (100 + rate)) : Math.round((example * rate) / 100);

  return (
    <div className="max-w-2xl">
      <h1 className="text-xl font-semibold text-foreground">Tax</h1>
      <p className="mt-1 text-sm text-muted">
        VAT on subscriptions and credit top-ups. Stripe gets a tax rate from these settings; changing the rate, label or
        inclusive setting creates a new one for new purchases. Existing subscriptions keep the rate they started with.
      </p>

      <Card className="mt-6">
        <form className="space-y-4" onSubmit={save}>
          {notice && <Banner variant="success">{notice}</Banner>}
          {error && !Object.keys(error.errors).length && <Banner>{error.message}</Banner>}

          <label className="flex items-center gap-3 text-sm text-foreground">
            <input
              type="checkbox"
              checked={form.enabled}
              onChange={(e) => setForm({ ...form, enabled: e.target.checked })}
              className="h-4 w-4 accent-[var(--color-accent)]"
            />
            Charge VAT
          </label>

          <div className="grid gap-4 sm:grid-cols-2">
            <Field label="Rate (%)" htmlFor="vat-rate" error={error?.fieldError("vat_rate")}>
              <Input
                id="vat-rate"
                type="number"
                min={0}
                max={100}
                step="0.01"
                value={form.rate}
                onChange={(e) => setForm({ ...form, rate: e.target.value })}
              />
            </Field>
            <Field label="Label on prices and invoices" htmlFor="vat-label" error={error?.fieldError("vat_label")}>
              <Input id="vat-label" value={form.label} onChange={(e) => setForm({ ...form, label: e.target.value })} />
            </Field>
          </div>

          <Field label="Prices" htmlFor="vat-inclusive" error={error?.fieldError("vat_inclusive")}>
            <select
              id="vat-inclusive"
              value={form.inclusive ? "inclusive" : "exclusive"}
              onChange={(e) => setForm({ ...form, inclusive: e.target.value === "inclusive" })}
              className={selectClass}
            >
              <option value="exclusive">Exclude VAT (VAT is added on top)</option>
              <option value="inclusive">Include VAT (VAT is part of the price)</option>
            </select>
            <p className="mt-1.5 text-xs text-muted tabular-nums">
              Example: a {formatMoney(example)} price →{" "}
              {form.inclusive
                ? `customer pays ${formatMoney(example)}, of which ${formatMoney(tax)} is ${form.label || "VAT"}`
                : `customer pays ${formatMoney(example + tax)} (${formatMoney(tax)} ${form.label || "VAT"})`}
              .
            </p>
          </Field>

          <div className="grid gap-4 sm:grid-cols-2">
            <Field label="Country" htmlFor="vat-country" error={error?.fieldError("vat_country")}>
              <Input
                id="vat-country"
                maxLength={2}
                value={form.country}
                onChange={(e) => setForm({ ...form, country: e.target.value.toUpperCase() })}
              />
            </Field>
            <Field label="Tax registration number (TRN)" htmlFor="vat-trn" error={error?.fieldError("vat_trn")}>
              <Input
                id="vat-trn"
                placeholder="100123456700003"
                value={form.trn ?? ""}
                onChange={(e) => setForm({ ...form, trn: e.target.value })}
              />
              <p className="mt-1.5 text-xs text-muted">Optional. Printed on Stripe invoices as the seller&apos;s tax ID.</p>
            </Field>
          </div>

          <p className="text-xs text-muted">
            Stripe:{" "}
            {!data.stripe_configured
              ? "not configured (set STRIPE_SECRET)."
              : data.stripe.tax_rate_id
                ? `tax rate ${data.stripe.tax_rate_id}${data.stripe.tax_id ? `, tax ID ${data.stripe.tax_id}` : ""}.`
                : "nothing synced yet."}
          </p>

          <Button type="submit" loading={saving}>
            Save
          </Button>
        </form>
      </Card>
    </div>
  );
}
