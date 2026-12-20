"use client";

import { useEffect, useMemo, useState } from "react";
import { Banner, Button, Card, Field, Input } from "@/components/ui";
import { ApiError, api } from "@/lib/api";
import { formatPlanPrice } from "@/lib/billing";
import type { CreditMeter, CreditPlan, CreditSettings, SeatCreditsMode } from "@/lib/types";
import { CreditsTabs, Segmented, Switch, formatCredits } from "./shared";

type SettingsResponse = { settings: CreditSettings; defaults: CreditSettings };

/**
 * Super admin → Credits → Settings (owner 2026-11-23: every credit rule is a setting).
 * One page that follows the life of a credit: what it costs → how people get it (subscriptions,
 * buying) → what it's spent on → what org admins control → how products enforce it.
 */
const SECTIONS = [
  { id: "price", title: "Credit price" },
  { id: "subscriptions", title: "Credits from subscriptions" },
  { id: "buying", title: "Buying credits" },
  { id: "usage", title: "What usage costs" },
  { id: "orgs", title: "Requests & alerts" },
  { id: "enforcement", title: "Enforcement" },
] as const;

export default function AdminCreditSettingsPage() {
  const [saved, setSaved] = useState<CreditSettings | null>(null);
  const [form, setForm] = useState<CreditSettings | null>(null);
  const [plans, setPlans] = useState<CreditPlan[]>([]);
  const [planEdits, setPlanEdits] = useState<Record<string, number>>({});
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [message, setMessage] = useState<{ kind: "success" | "danger"; text: string } | null>(null);
  const [saving, setSaving] = useState(false);
  const [newField, setNewField] = useState<Record<string, string>>({});
  const [alertsText, setAlertsText] = useState<string | null>(null);

  useEffect(() => {
    api.get<SettingsResponse>("/admin/credits/settings").then((r) => {
      setSaved(r.settings);
      setForm(r.settings);
    });
    api.get<{ plans: CreditPlan[] }>("/admin/credits/plans").then((r) => setPlans(r.plans));
  }, []);

  const dirty = useMemo(
    () => JSON.stringify(form) !== JSON.stringify(saved) || Object.keys(planEdits).length > 0,
    [form, saved, planEdits],
  );

  if (!form) {
    return (
      <div>
        <CreditsTabs />
        <div className="space-y-4">
          {[0, 1, 2].map((i) => (
            <div key={i} className="h-40 animate-pulse rounded-2xl bg-surface-hover" />
          ))}
        </div>
      </div>
    );
  }

  const set = <K extends keyof CreditSettings>(key: K, value: CreditSettings[K]) =>
    setForm((f) => (f ? { ...f, [key]: value } : f));
  const setMeter = (name: string, meter: CreditMeter) => set("meters", { ...form.meters, [name]: meter });
  const err = (key: string) =>
    errors[key]?.[0] ?? Object.entries(errors).find(([k]) => k.startsWith(`${key}.`))?.[1]?.[0];

  const currency = form.currency.toUpperCase();
  const creditPrice = Number(form.credit_price) || 0;
  const perPrice = Number(form.credits_per_price) || 0;
  const valueOfCredit = perPrice > 0 ? creditPrice / perPrice : 0;
  const creditsFor = (money: number) => (valueOfCredit > 0 ? money / valueOfCredit : 0);

  const seatCredits = (p: CreditPlan) => planEdits[p.id] ?? p.credits_per_seat;
  const setSeatCredits = (p: CreditPlan, value: number) =>
    setPlanEdits((e) => {
      const next = { ...e, [p.id]: value };
      if (value === p.credits_per_seat) delete next[p.id];
      return next;
    });

  const included = form.included_credits_expiry;
  const purchasedMonths = form.purchased_credits_expiry_months;

  async function save() {
    if (!form) return;
    setSaving(true);
    setErrors({});
    setMessage(null);
    const num = (v: unknown) => (v === null || v === undefined || String(v) === "" ? null : Number(v));
    try {
      const r = await api.put<SettingsResponse>("/admin/credits/settings", {
        ...form,
        credit_price: Number(form.credit_price),
        credits_per_price: Number(form.credits_per_price),
        ai_rate_per_minute: Number(form.ai_rate_per_minute),
        ai_rate_per_day: Number(form.ai_rate_per_day),
        credit_ask_min_balance: Number(form.credit_ask_min_balance) || 0,
        credit_requests_per_day: Number(form.credit_requests_per_day),
        credit_packs: form.credit_packs.map((p) => ({ credits: Number(p.credits), discount_percent: Number(p.discount_percent) || 0 })),
        included_credits_expiry: {
          mode: form.included_credits_expiry.mode,
          months: form.included_credits_expiry.mode === "months" ? num(form.included_credits_expiry.months) : null,
        },
        purchased_credits_expiry_months: num(form.purchased_credits_expiry_months),
      });
      for (const [id, credits] of Object.entries(planEdits)) {
        await api.put(`/admin/credits/plans/${id}`, { credits_per_seat: credits });
      }
      setSaved(r.settings);
      setForm(r.settings);
      setPlans((ps) => ps.map((p) => (planEdits[p.id] !== undefined ? { ...p, credits_per_seat: planEdits[p.id] } : p)));
      setPlanEdits({});
      setMessage({ kind: "success", text: "Settings saved. Products pick them up within a minute." });
    } catch (e) {
      if (e instanceof ApiError) {
        setErrors(e.errors);
        setMessage({ kind: "danger", text: e.status === 422 ? "Some values need fixing (see the highlighted fields)." : e.message });
      }
    } finally {
      setSaving(false);
    }
  }

  return (
    <div className="pb-28">
      <CreditsTabs />

      <div className="grid gap-8 lg:grid-cols-[12rem_1fr]">
        {/* Section menu */}
        <nav aria-label="Credit settings sections" className="hidden lg:block">
          <ol className="sticky top-6 space-y-1 text-sm">
            {SECTIONS.map((s, i) => (
              <li key={s.id}>
                <a href={`#${s.id}`} className="flex gap-2 rounded-lg px-3 py-1.5 text-muted hover:bg-surface-hover hover:text-foreground">
                  <span className="tabular-nums">{i + 1}.</span>
                  {s.title}
                </a>
              </li>
            ))}
          </ol>
        </nav>

        <div className="min-w-0 space-y-6">
          {/* 1. Price */}
          <Section id="price" n={1} title="Credit price" hint="What one credit costs. Changing how many credits a price buys only changes how big the numbers look; usage keeps the same real price.">
            <div className="grid gap-4 sm:grid-cols-3">
              <Field label="Currency" htmlFor="currency" error={err("currency")}>
                <Input id="currency" list="currencies" maxLength={3} value={currency} onChange={(e) => set("currency", e.target.value.toLowerCase())} />
                <datalist id="currencies">
                  {["USD", "AED", "EUR", "GBP", "SAR"].map((c) => (
                    <option key={c} value={c} />
                  ))}
                </datalist>
                <Hint>Used for top-up packs and subscription prices.</Hint>
              </Field>
              <Field label={`Price (${currency})`} htmlFor="credit_price" error={err("credit_price")}>
                <Input id="credit_price" type="number" min={0} step="any" value={form.credit_price} onChange={(e) => set("credit_price", e.target.value as unknown as number)} />
              </Field>
              <Field label="Buys this many credits" htmlFor="credits_per_price" error={err("credits_per_price")}>
                <Input id="credits_per_price" type="number" min={0} step="any" value={form.credits_per_price} onChange={(e) => set("credits_per_price", e.target.value as unknown as number)} />
              </Field>
            </div>
            <p className="mt-4 text-sm text-muted">
              <span className="font-medium text-foreground tabular-nums">
                {currency} {creditPrice} = {formatCredits(perPrice)} credits
              </span>{" "}
              · 1 credit = {currency} {valueOfCredit ? valueOfCredit.toPrecision(3) : "—"}
            </p>
            {saved && form.currency !== saved.currency && (
              <div className="mt-3">
                <Banner variant="info">
                  Switching the currency affects subscriptions too: paid plans show as out of sync until you sync them in Products → Plans, which creates new
                  Stripe prices in {currency}. Existing subscribers stay on their current currency; Stripe customers can&apos;t mix currencies.
                </Banner>
              </div>
            )}
          </Section>

          {/* 2. Subscriptions */}
          <Section id="subscriptions" n={2} title="Credits from subscriptions" hint="The credits each paid seat includes every month, where they go and when they expire.">
            <div className="overflow-x-auto rounded-xl border border-border">
              <table className="w-full text-sm">
                <thead className="border-b border-border text-left text-muted">
                  <tr>
                    <th className="px-4 py-2 font-medium">Plan</th>
                    <th className="px-4 py-2 font-medium">Price</th>
                    <th className="px-4 py-2 font-medium">Credits per seat / month</th>
                  </tr>
                </thead>
                <tbody>
                  {plans.map((p) => (
                    <tr key={p.id} className="border-b border-border last:border-0">
                      <td className="px-4 py-2">
                        <span className="font-medium text-foreground">{p.name}</span>
                        <span className="ml-2 text-xs text-muted">
                          {p.product?.name} · {p.scope === "organization" ? "Org" : "Solo"}
                          {!p.is_active && " · inactive"}
                        </span>
                      </td>
                      <td className="px-4 py-2 text-muted tabular-nums">
                        {formatPlanPrice(p)}
                      </td>
                      <td className="px-4 py-2">
                        <Input
                          aria-label={`${p.name} credits per seat per month`}
                          type="number"
                          min={0}
                          className="w-32 tabular-nums"
                          value={seatCredits(p)}
                          onChange={(e) => setSeatCredits(p, Math.max(0, Math.floor(Number(e.target.value) || 0)))}
                        />
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <Hint>
              Org plans: this amount × the org&apos;s seats. Solo plans: the user&apos;s own monthly credits (one seat). 0 = none. Changes apply from the next
              credit month.
            </Hint>

            <div className="mt-6 grid gap-x-8 gap-y-6 sm:grid-cols-2">
              <Choice label="Where seat credits go">
                <Segmented<SeatCreditsMode>
                  value={form.seat_credits_mode}
                  onChange={(v) => set("seat_credits_mode", v)}
                  options={[
                    { value: "pooled", label: "Org pool" },
                    { value: "per_seat", label: "Each member" },
                  ]}
                />
                <Hint>
                  {form.seat_credits_mode === "pooled"
                    ? "Shared by the whole org; admins split it with member limits (GitHub style)."
                    : "Each member owns their seat's credits and can't be limited on them; the org pool only holds bought credits (Figma style)."}
                </Hint>
              </Choice>

              <Choice label="What counts as a seat">
                <Segmented<CreditSettings["seat_credits_count"]>
                  value={form.seat_credits_count}
                  onChange={(v) => set("seat_credits_count", v)}
                  options={[
                    { value: "seats_bought", label: "Seats bought" },
                    { value: "members_assigned", label: "Members assigned" },
                  ]}
                />
                <Hint>
                  {form.seat_credits_count === "seats_bought"
                    ? "Every seat the org pays for earns credits, even before someone is assigned to it."
                    : "Only seats with a member assigned earn credits."}
                </Hint>
              </Choice>

              <Choice label="Seats added mid-month">
                <Segmented<CreditSettings["seat_increase_grant"]>
                  value={form.seat_increase_grant}
                  onChange={(v) => set("seat_increase_grant", v)}
                  options={[
                    { value: "full", label: "Full credits now" },
                    { value: "prorated", label: "Prorated" },
                    { value: "next_period", label: "Next month" },
                  ]}
                />
                <Hint>
                  {form.seat_increase_grant === "full"
                    ? "A new paid seat adds its whole monthly amount right away."
                    : form.seat_increase_grant === "prorated"
                      ? "A new paid seat adds credits for the days left in the credit month."
                      : "A new seat earns credits from the next credit month."}{" "}
                  Removed seats never take credits back.
                </Hint>
              </Choice>

              <Choice label="Credit month starts on">
                <Segmented<CreditSettings["credit_period"]>
                  value={form.credit_period}
                  onChange={(v) => set("credit_period", v)}
                  options={[
                    { value: "billing_date", label: "Billing date" },
                    { value: "calendar", label: "The 1st" },
                  ]}
                />
                <Hint>
                  {form.credit_period === "billing_date"
                    ? "Each subscription's own date (subscribed on the 15th → credits renew on the 15th)."
                    : "The 1st of every month (UTC) for everyone."}
                </Hint>
              </Choice>

              <Choice label="Unused monthly credits expire" error={err("included_credits_expiry")}>
                <Expiry
                  id="included-expiry"
                  options={[
                    { value: "month_end", label: "End of month" },
                    { value: "months", label: "After" },
                    { value: "never", label: "Never" },
                  ]}
                  mode={included.mode}
                  months={included.months}
                  onChange={(mode, months) => set("included_credits_expiry", { mode: mode as typeof included.mode, months })}
                />
                <Hint>
                  {included.mode === "month_end"
                    ? "What's left disappears when the credit month ends."
                    : included.mode === "months"
                      ? "Each month's credits last this many months, then disappear."
                      : "What's left carries over to the next month."}{" "}
                  Spending always uses monthly credits before bought ones.
                </Hint>
              </Choice>
            </div>
          </Section>

          {/* 3. Buying */}
          <Section id="buying" n={3} title="Buying credits" hint="Packs people can buy with a card (Stripe Checkout, one-off). Solo users buy for themselves; in an org only owners and admins buy, for the org pool.">
            <div className="overflow-x-auto rounded-xl border border-border">
              <table className="w-full text-sm">
                <thead className="border-b border-border text-left text-muted">
                  <tr>
                    <th className="px-4 py-2 font-medium">Credits</th>
                    <th className="px-4 py-2 font-medium">Discount %</th>
                    <th className="px-4 py-2 font-medium">Price</th>
                    <th />
                  </tr>
                </thead>
                <tbody>
                  {form.credit_packs.map((pack, i) => {
                    const full = (Number(pack.credits) || 0) * valueOfCredit;
                    const price = full * (1 - (Number(pack.discount_percent) || 0) / 100);
                    const update = (patch: Partial<typeof pack>) =>
                      set("credit_packs", form.credit_packs.map((p, j) => (j === i ? { ...p, ...patch } : p)));
                    return (
                      <tr key={i} className="border-b border-border last:border-0">
                        <td className="px-4 py-2">
                          <Input aria-label={`Pack ${i + 1} credits`} type="number" min={1} className="w-36 tabular-nums" value={pack.credits} onChange={(e) => update({ credits: e.target.value as unknown as number })} />
                        </td>
                        <td className="px-4 py-2">
                          <Input aria-label={`Pack ${i + 1} discount`} type="number" min={0} max={90} step="any" className="w-24 tabular-nums" value={pack.discount_percent} onChange={(e) => update({ discount_percent: e.target.value as unknown as number })} />
                        </td>
                        <td className="whitespace-nowrap px-4 py-2 tabular-nums text-foreground">
                          {currency} {price.toFixed(2)}
                          {Number(pack.discount_percent) > 0 && <span className="ml-2 text-xs text-muted line-through">{full.toFixed(2)}</span>}
                        </td>
                        <td className="px-4 py-2 text-right">
                          <Button variant="ghost" onClick={() => set("credit_packs", form.credit_packs.filter((_, j) => j !== i))}>
                            Remove
                          </Button>
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
            <div className="mt-3 flex items-center justify-between gap-4">
              <Hint>Price = credits at the credit price, minus the discount (at most 90%). No packs = no Top up offer.</Hint>
              <Button variant="secondary" onClick={() => set("credit_packs", [...form.credit_packs, { credits: 1000, discount_percent: 0 }])}>
                Add pack
              </Button>
            </div>
            {err("credit_packs") && <p className="mt-2 text-xs text-danger">{err("credit_packs")}</p>}

            <div className="mt-6 max-w-md">
              <Choice label="Bought credits expire" error={err("purchased_credits_expiry_months")}>
                <Expiry
                  id="bought-expiry"
                  options={[
                    { value: "months", label: "After" },
                    { value: "never", label: "Never" },
                  ]}
                  mode={purchasedMonths === null || String(purchasedMonths) === "" ? "never" : "months"}
                  months={purchasedMonths}
                  onChange={(mode, months) => set("purchased_credits_expiry_months", mode === "months" ? (months ?? 12) : null)}
                />
                <Hint>Counted from the day they were bought (or granted by a super admin).</Hint>
              </Choice>
            </div>
          </Section>

          {/* 4. Usage */}
          <Section id="usage" n={4} title="What usage costs" hint={`How each product's usage turns into credits. Prices are ${currency} per 1 million units of what the product reports.`}>
            <div className="space-y-6">
              {Object.entries(form.meters).map(([name, meter]) => (
                <div key={name} className="rounded-xl border border-border p-4">
                  <div className="grid gap-4 sm:grid-cols-2">
                    <Field label="Name" htmlFor={`${name}-label`}>
                      <Input id={`${name}-label`} value={meter.label} onChange={(e) => setMeter(name, { ...meter, label: e.target.value })} />
                      <Hint>
                        <code>{name}</code> · product {meter.product ?? "any"}
                      </Hint>
                    </Field>
                  </div>
                  <table className="mt-4 w-full text-sm">
                    <thead className="text-left text-muted">
                      <tr>
                        <th className="py-1 font-medium">Reported as</th>
                        <th className="py-1 font-medium">{currency} per 1M</th>
                        <th className="py-1 font-medium">= credits per 1k</th>
                        <th />
                      </tr>
                    </thead>
                    <tbody>
                      {Object.entries(meter.prices).map(([field, price]) => (
                        <tr key={field}>
                          <td className="py-1.5 pr-3">
                            <code className="text-foreground">{field}</code>
                          </td>
                          <td className="py-1.5 pr-3">
                            <Input
                              aria-label={`${field} price`}
                              type="number"
                              min={0}
                              step="any"
                              className="w-32 tabular-nums"
                              value={price}
                              onChange={(e) => setMeter(name, { ...meter, prices: { ...meter.prices, [field]: e.target.value as unknown as number } })}
                            />
                          </td>
                          <td className="py-1.5 pr-3 text-muted tabular-nums">{formatCredits(creditsFor((Number(price) || 0) / 1000), 4)}</td>
                          <td className="py-1.5 text-right">
                            <Button
                              variant="ghost"
                              onClick={() => {
                                const prices = { ...meter.prices };
                                delete prices[field];
                                setMeter(name, { ...meter, prices });
                              }}
                            >
                              Remove
                            </Button>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                  <div className="mt-3 flex gap-2">
                    <Input
                      aria-label="New usage field"
                      placeholder="new_usage_field"
                      className="max-w-xs"
                      value={newField[name] ?? ""}
                      onChange={(e) => setNewField((f) => ({ ...f, [name]: e.target.value.trim() }))}
                    />
                    <Button
                      variant="secondary"
                      disabled={!newField[name]}
                      onClick={() => {
                        setMeter(name, { ...meter, prices: { ...meter.prices, [newField[name]]: 0 } });
                        setNewField((f) => ({ ...f, [name]: "" }));
                      }}
                    >
                      Add field
                    </Button>
                  </div>
                  <Hint>Each row prices one number the product reports (e.g. output_tokens). Anything not listed is free; 0 = free.</Hint>
                </div>
              ))}
            </div>
            {err("meters") && <p className="mt-2 text-xs text-danger">{err("meters")}</p>}
          </Section>

          {/* 5. Requests & alerts (member limits are the org owners' call: org credits page) */}
          <Section id="orgs" n={5} title="Requests & alerts" hint="Platform-wide rules. How much each member may use is set by each org's owners and admins on their own credits page.">
            <div className="grid gap-6 sm:grid-cols-2">
              <Field label="“Notify admin” requests / member / day" htmlFor="crpd" error={err("credit_requests_per_day")}>
                <Input id="crpd" type="number" min={1} value={form.credit_requests_per_day} onChange={(e) => set("credit_requests_per_day", e.target.value as unknown as number)} />
                <Hint>When a member runs out, each press emails the org&apos;s owners and admins. Protects inboxes from spam. Minimum 1.</Hint>
              </Field>
              <Field label="Default usage alerts (% used)" htmlFor="alerts" error={err("credit_alert_thresholds")}>
                <Input
                  id="alerts"
                  placeholder="No alerts"
                  value={alertsText ?? form.credit_alert_thresholds.join(", ")}
                  onChange={(e) => {
                    setAlertsText(e.target.value);
                    set("credit_alert_thresholds", e.target.value.split(/[ ,]+/).filter(Boolean).map((v) => Number(v)));
                  }}
                />
                <Hint>Comma-separated, e.g. 80, 100. Used by solo users and by orgs that haven&apos;t set their own. Empty = none.</Hint>
              </Field>
            </div>
          </Section>

          {/* 6. Enforcement */}
          <Section id="enforcement" n={6} title="Enforcement" hint="What products (Intelligence AI today) apply. They pick up changes within about a minute.">
            <div className="grid gap-6 sm:grid-cols-3">
              <Switch
                checked={form.credits_enforced}
                onChange={(v) => set("credits_enforced", v)}
                label="Enforce credits"
                hint={
                  form.credits_enforced
                    ? "On: at a balance of 0 or less, AI is blocked until credits are added or renewed."
                    : "Off (shadow mode): usage is counted and deducted, nobody is blocked."
                }
              />
              <Field label="AI questions per minute" htmlFor="rpm" error={err("ai_rate_per_minute")}>
                <Input id="rpm" type="number" min={1} value={form.ai_rate_per_minute} onChange={(e) => set("ai_rate_per_minute", e.target.value as unknown as number)} />
                <Hint>Per person. Applies even with credits left.</Hint>
              </Field>
              <Field label="AI questions per day" htmlFor="rpd" error={err("ai_rate_per_day")}>
                <Input id="rpd" type="number" min={1} value={form.ai_rate_per_day} onChange={(e) => set("ai_rate_per_day", e.target.value as unknown as number)} />
                <Hint>Per person, across orgs and personal use.</Hint>
              </Field>
            </div>
            <div className="mt-6 border-t border-border pt-6">
              <div className="max-w-sm">
              <Field label="Can ask while credits are above" htmlFor="ask-min" error={err("credit_ask_min_balance")}>
                <Input id="ask-min" type="number" step="any" value={form.credit_ask_min_balance} onChange={(e) => set("credit_ask_min_balance", e.target.value as unknown as number)} />
                <Hint>
                  Each answer is charged after it&apos;s given, so a balance can dip below this. At or below it, people see &ldquo;out of credits&rdquo;. 0 = until
                  credits run out.
                </Hint>
              </Field>
              </div>
            </div>
          </Section>
        </div>
      </div>

      {/* Save bar */}
      <div className="fixed inset-x-0 bottom-0 border-t border-border bg-surface/95 backdrop-blur">
        <div className="mx-auto flex max-w-5xl items-center justify-between gap-4 px-4 py-3">
          <div className="min-w-0 flex-1">
            {message ? (
              <Banner variant={message.kind}>{message.text}</Banner>
            ) : (
              <p className="text-sm text-muted">{dirty ? "You have unsaved changes." : "All changes saved."}</p>
            )}
          </div>
          <div className="flex gap-2">
            <Button
              variant="secondary"
              disabled={!dirty || saving}
              onClick={() => {
                setForm(saved);
                setPlanEdits({});
                setAlertsText(null);
                setErrors({});
                setMessage(null);
              }}
            >
              Discard
            </Button>
            <Button onClick={save} loading={saving} disabled={!dirty}>
              Save changes
            </Button>
          </div>
        </div>
      </div>
    </div>
  );
}

/** One plain-words line under a control: what it does, who it affects, what empty / 0 means. */
function Hint({ children }: { children: React.ReactNode }) {
  return <p className="mt-1.5 text-xs leading-relaxed text-muted">{children}</p>;
}

function Section({ id, n, title, hint, children }: { id: string; n: number; title: string; hint: string; children: React.ReactNode }) {
  return (
    <section id={id} className="scroll-mt-6">
      <Card>
        <h2 className="text-base font-semibold text-foreground">
          <span className="mr-2 text-muted tabular-nums">{n}.</span>
          {title}
        </h2>
        <p className="mb-5 mt-1 text-sm text-muted">{hint}</p>
        {children}
      </Card>
    </section>
  );
}

function Choice({ label, error, children }: { label: string; error?: string; children: React.ReactNode }) {
  return (
    <div>
      <p className="mb-1.5 text-sm font-medium text-foreground">{label}</p>
      {children}
      {error && <p className="mt-1 text-xs text-danger">{error}</p>}
    </div>
  );
}

/** The one expiry control used for both kinds of credits: a mode, plus months when "After" is picked. */
function Expiry({
  id,
  options,
  mode,
  months,
  onChange,
}: {
  id: string;
  options: { value: string; label: string }[];
  mode: string;
  months: number | null;
  onChange: (mode: string, months: number | null) => void;
}) {
  return (
    <div className="flex flex-wrap items-center gap-3">
      <Segmented<string> value={mode} onChange={(m) => onChange(m, m === "months" ? (months ?? 12) : null)} options={options} />
      {mode === "months" && (
        <label htmlFor={id} className="flex items-center gap-2 text-sm text-foreground">
          <Input
            id={id}
            type="number"
            min={1}
            max={120}
            className="w-20 tabular-nums"
            value={months ?? ""}
            onChange={(e) => onChange("months", e.target.value === "" ? null : Math.max(1, Math.floor(Number(e.target.value) || 1)))}
          />
          months
        </label>
      )}
    </div>
  );
}
