"use client";

import { CouponField } from "./CouponField";
import { useEffect, useState, type ReactNode } from "react";
import { Banner } from "@/components/ui";
import { ApiError, api } from "@/lib/api";
import type { CreditHistoryRow, CreditUsageRow } from "@/lib/types";

/** Whole numbers where possible, up to 2 decimals. */
export function formatCredits(n: number | null | undefined): string {
  return (Number.isFinite(n as number) ? (n as number) : 0).toLocaleString("en-US", { maximumFractionDigits: 2 });
}

export function formatDay(iso: string): string {
  return new Date(iso).toLocaleDateString("en-GB", { day: "numeric", month: "short", year: "numeric" });
}

/** Number-forward stat: value as the hero, label underneath. */
export function CreditStat({ value, label, negative }: { value: ReactNode; label: string; negative?: boolean }) {
  return (
    <div>
      <p className={`text-3xl font-semibold tabular-nums tracking-tight ${negative ? "text-danger" : "text-foreground"}`}>{value}</p>
      <p className="mt-1 text-sm text-muted">{label}</p>
    </div>
  );
}

type Pack = { index: number; credits: number; discount_percent: number; amount_minor: number; full_amount_minor: number };
type PacksResponse = {
  currency: string;
  stripe_configured: boolean;
  /** null when VAT is off; prices are before tax unless `inclusive`. */
  vat: { label: string; rate: number; inclusive: boolean } | null;
  packs: Pack[];
};

export function formatAmount(minor: number, currency: string): string {
  try {
    return (minor / 100).toLocaleString("en-US", { style: "currency", currency: currency.toUpperCase(), maximumFractionDigits: minor % 100 === 0 ? 0 : 2 });
  } catch {
    return `${currency.toUpperCase()} ${(minor / 100).toFixed(2)}`;
  }
}

/**
 * Top up credits with a one-off Stripe Checkout. `path` = the checkout endpoint
 * (/profile/credits/checkout or /orgs/{slug}/credits/checkout). On return (?topup=success&session_id=)
 * it confirms the payment and calls onDone so the page reloads its numbers.
 */
export function TopUp({ path, onDone }: { path: string; onDone: () => void }) {
  const [open, setOpen] = useState(false);
  const [data, setData] = useState<PacksResponse | null>(null);
  const [busy, setBusy] = useState<number | null>(null);
  const [notice, setNotice] = useState<{ kind: "success" | "danger" | "info"; text: string } | null>(null);
  // A discount code for credit packs (priced locally; checked again at checkout).
  const [couponCode, setCouponCode] = useState<string | null>(null);

  useEffect(() => {
    api.get<PacksResponse>("/credits/packs").then(setData).catch(() => setData(null));
  }, []);

  useEffect(() => {
    const params = new URLSearchParams(window.location.search);
    const state = params.get("topup");
    const session = params.get("session_id");
    if (!state) return;
    window.history.replaceState(null, "", window.location.pathname);
    if (state === "canceled") {
      setNotice({ kind: "info", text: "Top-up canceled. You weren't charged." });
      return;
    }
    if (state === "success" && params.get("free") === "1") {
      setNotice({ kind: "success", text: "Credits added with your code. Nothing was charged." });
      onDone();
      return;
    }
    if (!session) return;
    let tries = 0;
    const check = () =>
      api
        .get<{ paid: boolean; credits: number }>(`/credits/checkout-sessions/${session}`)
        .then((r) => {
          if (r.paid) {
            setNotice({ kind: "success", text: `${formatCredits(r.credits)} credits added.` });
            onDone();
          } else if (++tries < 8) setTimeout(check, 2000);
          else setNotice({ kind: "info", text: "Your payment is still processing. Credits appear as soon as it clears." });
        })
        .catch(() => setNotice({ kind: "danger", text: "We couldn't confirm the top-up. If you were charged, the credits will appear shortly." }));
    check();
  }, [onDone]);

  async function buy(index: number) {
    setBusy(index);
    try {
      const r = await api.post<{ checkout_url: string }>(path, { pack: index, ...(couponCode ? { coupon_code: couponCode } : {}) });
      window.location.href = r.checkout_url;
    } catch (e) {
      setNotice({ kind: "danger", text: e instanceof ApiError ? (e.fieldError("coupon_code") ?? e.message) : "Checkout couldn't start." });
      setBusy(null);
    }
  }

  const configured = data?.stripe_configured ?? false;

  return (
    <div className="relative flex flex-col items-end gap-2">
      <button
        type="button"
        disabled={!configured}
        onClick={() => setOpen((v) => !v)}
        title={configured ? undefined : "Payments aren't set up yet"}
        className="inline-flex items-center rounded-full bg-accent px-4 py-2 text-sm font-medium text-on-accent transition-colors hover:bg-accent-hover disabled:cursor-not-allowed disabled:bg-surface-hover disabled:text-muted"
      >
        Top up
      </button>
      {data && !configured && <p className="text-xs text-muted">Payments aren&apos;t set up yet (Stripe not configured).</p>}
      {notice && (
        <div className="max-w-xs">
          <Banner variant={notice.kind}>{notice.text}</Banner>
        </div>
      )}
      {open && data && configured && (
        <div className="absolute right-0 top-11 z-20 w-80 rounded-2xl border border-border bg-surface p-2 shadow-lg">
          {data.packs.map((p) => (
            <button
              key={p.index}
              type="button"
              disabled={busy !== null}
              onClick={() => buy(p.index)}
              className="flex w-full items-center justify-between gap-6 rounded-xl px-3 py-2.5 text-left text-sm transition-colors hover:bg-surface-hover disabled:opacity-60"
            >
              <span className="font-medium text-foreground tabular-nums">{formatCredits(p.credits)} credits</span>
              <span className="tabular-nums text-foreground">
                {p.discount_percent > 0 && <span className="mr-2 text-xs text-muted line-through">{formatAmount(p.full_amount_minor, data.currency)}</span>}
                {busy === p.index ? "…" : formatAmount(p.amount_minor, data.currency)}
                {data.vat && <span className="ml-1 text-xs text-muted">{data.vat.inclusive ? `incl. ${data.vat.label}` : `+ ${data.vat.label}`}</span>}
              </span>
            </button>
          ))}
          <div className="px-3 pt-2">
            <CouponField
              applied={couponCode}
              description="applied at checkout"
              onApply={async (code) => {
                const org = path.match(/^\/orgs\/([^/]+)\//)?.[1];
                // Valid if it applies to at least one pack (a code can be limited to some packs).
                let lastError: unknown = null;
                for (const p of data.packs) {
                  try {
                    await api.post("/coupons/check", { code, pack: p.index, ...(org ? { org } : {}) });
                    setCouponCode(code);
                    return;
                  } catch (e) {
                    lastError = e;
                  }
                }
                throw lastError;
              }}
              onRemove={() => setCouponCode(null)}
            />
          </div>
          <p className="px-3 pb-1 pt-2 text-xs text-muted">
            Paid once through Stripe.
            {data.vat && (data.vat.inclusive ? ` Prices include ${data.vat.rate}% ${data.vat.label}.` : ` ${data.vat.rate}% ${data.vat.label} is added at checkout.`)} Purchased credits
            don&apos;t reset monthly.
          </p>
        </div>
      )}
    </div>
  );
}

export function UsageTable({ rows, by, empty }: { rows: CreditUsageRow[]; by: "member" | "product"; empty: string }) {
  if (rows.length === 0) return <p className="py-4 text-sm text-muted">{empty}</p>;
  const max = Math.max(...rows.map((r) => r.credits), 1);
  return (
    <ul className="divide-y divide-border">
      {rows.map((r, i) => (
        <li key={i} className="py-3">
          <div className="flex items-baseline justify-between gap-4 text-sm">
            <span className="truncate text-foreground">{by === "member" ? (r.user?.name ?? "Former member") : (r.product?.name ?? "—")}</span>
            <span className="shrink-0 tabular-nums text-foreground">
              {formatCredits(r.credits)} <span className="text-muted">· {r.count} {r.count === 1 ? "use" : "uses"}</span>
            </span>
          </div>
          <div className="mt-2 h-1.5 rounded-full bg-surface-hover">
            <div className="h-1.5 rounded-full bg-foreground/70" style={{ width: `${Math.max(2, (r.credits / max) * 100)}%` }} />
          </div>
        </li>
      ))}
    </ul>
  );
}

const TYPE_LABEL: Record<CreditHistoryRow["type"], string> = {
  grant: "Monthly credits",
  expire: "Unused credits expired",
  usage: "Used",
  topup: "Top-up",
  adjust: "Adjustment",
};

/** "All products" + each product seen in the rows; shown only when there are two or more. */
export function ProductFilter({ products, value, onChange }: { products: string[]; value: string; onChange: (v: string) => void }) {
  if (products.length < 2) return null;
  return (
    <label className="mb-3 flex items-center gap-2 text-sm text-muted">
      Product
      <select
        value={value}
        onChange={(e) => onChange(e.target.value)}
        className="rounded-lg border border-border bg-surface px-2.5 py-1.5 text-sm text-foreground"
      >
        <option value="">All products</option>
        {products.map((p) => (
          <option key={p} value={p}>
            {p}
          </option>
        ))}
      </select>
    </label>
  );
}

export function HistoryTable({ rows: allRows, showWallet, hideBalance }: { rows: CreditHistoryRow[]; showWallet?: boolean; hideBalance?: boolean }) {
  const [product, setProduct] = useState("");
  if (allRows.length === 0) return <p className="py-6 text-center text-sm text-muted">No credit activity yet.</p>;
  const products = [...new Set(allRows.map((e) => e.product).filter((p): p is string => Boolean(p)))].sort();
  const rows = product ? allRows.filter((e) => e.product === product) : allRows;
  return (
    <div className="overflow-x-auto">
      <ProductFilter products={products} value={product} onChange={setProduct} />
      <table className="w-full text-sm">
        <thead className="border-b border-border text-left text-muted">
          <tr>
            <th className="py-2 pr-4 font-medium">Date</th>
            <th className="py-2 pr-4 font-medium">Activity</th>
            {showWallet && <th className="py-2 pr-4 font-medium">Credits from</th>}
            <th className="py-2 pr-4 text-right font-medium">Amount</th>
            {!hideBalance && <th className="py-2 text-right font-medium">Balance</th>}
          </tr>
        </thead>
        <tbody>
          {rows.map((e) => (
            <tr key={e.id} className="border-b border-border last:border-0">
              <td className="whitespace-nowrap py-2.5 pr-4 text-muted tabular-nums">{formatDay(e.created_at)}</td>
              <td className="py-2.5 pr-4 text-foreground">
                {TYPE_LABEL[e.type] ?? e.type}
                {(e.user || e.product) && (
                  <span className="text-muted">
                    {" "}
                    · {[e.user, e.product].filter(Boolean).join(" in ")}
                  </span>
                )}
              </td>
              {showWallet && (
                <td className="py-2.5 pr-4 text-muted">
                  {e.wallet?.kind === "seat" ? `${e.wallet.user ?? "Member"}'s seat` : e.wallet?.kind === "org" ? "Org pool" : "Personal"}
                </td>
              )}
              <td className={`py-2.5 pr-4 text-right tabular-nums ${e.amount < 0 ? "text-foreground" : "text-emerald-500"}`}>
                {e.amount > 0 ? "+" : ""}
                {formatCredits(e.amount)}
              </td>
              {!hideBalance && (
                <td className={`py-2.5 text-right tabular-nums ${(e.balance_after ?? 0) < 0 ? "text-danger" : "text-muted"}`}>{formatCredits(e.balance_after)}</td>
              )}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

/** Credits used per day this credit month (simple bars; hover shows the day and amount). */
export function DailyChart({ days }: { days: { day: string; credits: number }[] }) {
  const max = Math.max(1, ...days.map((d) => d.credits));
  const today = new Date().toISOString().slice(0, 10);
  return (
    <div>
      <h3 className="text-sm font-medium text-foreground">Per day · this credit month</h3>
      <div className="mt-3 flex h-32 items-end gap-[3px]" role="img" aria-label="Credits used per day this credit month">
        {days.map((d) => (
          <div key={d.day} className="group relative flex h-full flex-1 items-end">
            <div
              className={`w-full rounded-t-sm ${d.day > today ? "bg-border/40" : d.credits > 0 ? "bg-chart" : "bg-border"}`}
              style={{ height: `${d.credits > 0 ? Math.max(4, (d.credits / max) * 100) : 2}%` }}
            />
            <span className="pointer-events-none absolute -top-7 left-1/2 hidden -translate-x-1/2 whitespace-nowrap rounded bg-foreground px-1.5 py-0.5 text-[11px] text-background group-hover:block">
              {formatDay(d.day)} · {formatCredits(d.credits)}
            </span>
          </div>
        ))}
      </div>
      <div className="mt-1 flex justify-between text-[11px] text-muted">
        <span>{days[0] && formatDay(days[0].day)}</span>
        <span>{days.length > 0 && formatDay(days[days.length - 1].day)}</span>
      </div>
    </div>
  );
}

/** The last six credit months, oldest first. */
export function MonthlyStrip({ months }: { months: { start: string; credits: number }[] }) {
  const max = Math.max(1, ...months.map((m) => m.credits));
  return (
    <div className="mt-6">
      <h3 className="text-sm font-medium text-foreground">Per credit month · last 6</h3>
      <ul className="mt-3 grid grid-cols-6 gap-3">
        {months.map((m, i) => (
          <li key={m.start} className="text-center">
            <div className="flex h-16 items-end">
              <div className={`w-full rounded-t-sm ${i === months.length - 1 ? "bg-chart" : "bg-border"}`} style={{ height: `${m.credits > 0 ? Math.max(6, (m.credits / max) * 100) : 3}%` }} />
            </div>
            <p className="mt-1 text-xs tabular-nums text-foreground">{formatCredits(m.credits)}</p>
            <p className="text-[11px] text-muted">{new Date(m.start).toLocaleDateString("en-GB", { month: "short" })}</p>
          </li>
        ))}
      </ul>
    </div>
  );
}

/**
 * A solo user's own alert thresholds (PUT /profile/credits/settings). Empty = no alerts;
 * "Use the default" goes back to the platform default.
 */
export function AlertThresholds({ thresholds, custom, onSaved }: { thresholds: number[]; custom: boolean; onSaved: () => void }) {
  const [text, setText] = useState(thresholds.join(", "));
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [saved, setSaved] = useState(false);
  const parsed = text
    .split(/[ ,]+/)
    .filter(Boolean)
    .map((v) => Number(v));
  const dirty = parsed.join(",") !== thresholds.join(",");

  async function put(value: number[] | null) {
    setSaving(true);
    setError(null);
    setSaved(false);
    try {
      const r = await api.put<{ settings: { alert_thresholds: number[] } }>("/profile/credits/settings", { alert_thresholds: value });
      setText(r.settings.alert_thresholds.join(", "));
      setSaved(true);
      onSaved();
    } catch (e) {
      setError(e instanceof ApiError ? (e.fieldError("alert_thresholds") ?? e.fieldError("alert_thresholds.0") ?? e.message) : "Couldn't save.");
    } finally {
      setSaving(false);
    }
  }

  return (
    <div>
      <p className="text-sm font-medium text-foreground">Usage alerts</p>
      <p className="mt-1 text-xs text-muted">We email you when this much of the month&apos;s credits is used, once per credit month.</p>
      <div className="mt-3 flex flex-wrap items-center gap-3">
        <div className="w-40">
          <input
            aria-label="Alert at % used"
            placeholder="No alerts"
            value={text}
            onChange={(e) => {
              setText(e.target.value);
              setSaved(false);
            }}
            className="w-full rounded-lg border border-border bg-surface px-3 py-2 text-sm text-foreground placeholder:text-muted focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent"
          />
        </div>
        <span className="text-sm text-muted">% used</span>
        <button
          type="button"
          disabled={saving || !dirty || parsed.some((n) => !Number.isFinite(n))}
          onClick={() => put(parsed)}
          className="rounded-lg border border-border bg-surface px-4 py-2 text-sm font-medium text-foreground hover:bg-surface-hover disabled:cursor-not-allowed disabled:opacity-50"
        >
          {saving ? "…" : "Save"}
        </button>
        {custom && (
          <button type="button" disabled={saving} onClick={() => put(null)} className="text-sm text-muted hover:text-foreground">
            Use the default
          </button>
        )}
      </div>
      <p className="mt-2 text-xs text-muted">
        Comma-separated, e.g. 80, 100. Empty = no alerts. {custom ? "Your own setting." : "Currently the default."}
        {saved && " Saved."}
      </p>
      {error && <p className="mt-1 text-xs text-danger">{error}</p>}
    </div>
  );
}
