"use client";

import Link from "next/link";
import { useCallback, useEffect, useState, type ReactNode } from "react";
import { api, ApiError } from "@/lib/api";
import { formatDate, formatMoney, formatPlanPrice } from "@/lib/billing";
import type { Plan, Subscription } from "@/lib/types";
import { Banner, Button, Card } from "./ui";

/** One admin audit row (GET admin/audit, detail `audit`). */
export type AuditEntry = {
  /** admin = a super-admin write; customer = an org owner/admin changing their own org. */
  source?: "admin" | "customer";
  id: string;
  action: string;
  actor: { id: string; name: string; email: string } | null;
  target_type: string | null;
  target_id: string | null;
  target_label: string | null;
  before: Record<string, unknown> | null;
  after: Record<string, unknown> | null;
  reason: string | null;
  ip: string | null;
  created_at: string;
};

export type AdminSession = {
  id: string;
  user_agent: string | null;
  ip: string | null;
  created_at: string;
  last_seen_at: string | null;
  revoked_at: string | null;
  revoked_reason?: string | null;
};

type BillingInfo = {
  subscriptions: (Subscription & { product: { id: string; name: string; slug: string } | null })[];
  plans: Plan[];
  products: { id: string; name: string; slug: string }[];
  stripe_customer_id: string | null;
  stripe_customer_url: string | null;
};

type Invoice = {
  id: string;
  number: string | null;
  created: number;
  total: number;
  currency: string;
  status: string | null;
  hosted_invoice_url: string | null;
};

export type DetailSection = { id: string; title: string };

/** Left section nav + content column (same pattern as Admin → Credits settings). */
export function DetailLayout({ back, title, subtitle, badges, sections, children }: {
  back: { href: string; label: string };
  title: string;
  subtitle?: ReactNode;
  badges?: ReactNode;
  sections: DetailSection[];
  children: ReactNode;
}) {
  return (
    <div className="pb-20">
      <Link href={back.href} className="mb-2 inline-block text-sm text-muted hover:text-foreground">
        ← {back.label}
      </Link>
      <div className="mb-6 flex flex-wrap items-center gap-3">
        <h1 className="text-xl font-semibold text-foreground">{title}</h1>
        {badges}
      </div>
      {subtitle && <div className="-mt-4 mb-6 text-sm text-muted">{subtitle}</div>}
      <div className="grid gap-8 lg:grid-cols-[12rem_1fr]">
        <nav aria-label="Sections" className="hidden lg:block">
          <ol className="sticky top-6 space-y-1 text-sm">
            {sections.map((s) => (
              <li key={s.id}>
                <a href={`#${s.id}`} className="block rounded-lg px-3 py-1.5 text-muted hover:bg-surface-hover hover:text-foreground">
                  {s.title}
                </a>
              </li>
            ))}
          </ol>
        </nav>
        <div className="min-w-0 space-y-6">{children}</div>
      </div>
    </div>
  );
}

export function Section({ id, title, hint, action, children }: { id: string; title: string; hint?: string; action?: ReactNode; children: ReactNode }) {
  return (
    <section id={id} className="scroll-mt-6">
      <Card>
        <div className="mb-4 flex flex-wrap items-start justify-between gap-3">
          <div>
            <h2 className="text-base font-semibold text-foreground">{title}</h2>
            {hint && <p className="mt-1 text-sm text-muted">{hint}</p>}
          </div>
          {action}
        </div>
        {children}
      </Card>
    </section>
  );
}

export function Pill({ tone = "neutral", children }: { tone?: "neutral" | "good" | "warn" | "bad"; children: ReactNode }) {
  const tones = {
    neutral: "bg-surface-hover text-muted",
    good: "bg-emerald-500/10 text-emerald-500",
    warn: "bg-amber-500/10 text-amber-500",
    bad: "bg-danger/10 text-danger",
  };
  return <span className={`inline-block whitespace-nowrap rounded-full px-2 py-0.5 text-xs ${tones[tone]}`}>{children}</span>;
}

export function Facts({ rows }: { rows: [string, ReactNode][] }) {
  return (
    <dl className="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
      {rows.map(([k, v]) => (
        <div key={k}>
          <dt className="text-muted">{k}</dt>
          <dd className="mt-0.5 text-foreground">{v ?? "—"}</dd>
        </div>
      ))}
    </dl>
  );
}

/**
 * A risky action: inline confirm with an optional/required reason, then `run(reason)`.
 */
export function ConfirmAction({
  label,
  confirmLabel,
  variant = "secondary",
  reasonRequired = false,
  prompt,
  run,
}: {
  label: string;
  confirmLabel?: string;
  variant?: "secondary" | "danger" | "primary";
  reasonRequired?: boolean;
  prompt?: string;
  run: (reason: string | null) => Promise<void>;
}) {
  const [open, setOpen] = useState(false);
  const [reason, setReason] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  if (!open) {
    return (
      <Button variant={variant} onClick={() => setOpen(true)}>
        {label}
      </Button>
    );
  }

  return (
    <div className="w-full space-y-2 rounded-xl border border-border p-3 sm:w-auto sm:min-w-80">
      {prompt && <p className="text-sm text-foreground">{prompt}</p>}
      <input
        aria-label="Reason"
        placeholder={reasonRequired ? "Reason (required)" : "Reason (optional)"}
        value={reason}
        onChange={(e) => setReason(e.target.value)}
        className="w-full rounded-lg border border-border bg-surface px-3 py-1.5 text-sm text-foreground focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent"
      />
      {error && <p className="text-xs text-danger">{error}</p>}
      <div className="flex gap-2">
        <Button
          variant={variant === "secondary" ? "primary" : variant}
          loading={busy}
          disabled={reasonRequired && !reason.trim()}
          onClick={async () => {
            setBusy(true);
            setError(null);
            try {
              await run(reason.trim() || null);
              setOpen(false);
              setReason("");
            } catch (e) {
              setError(e instanceof ApiError ? (Object.values(e.errors)[0]?.[0] ?? e.message) : "That didn't work.");
            } finally {
              setBusy(false);
            }
          }}
        >
          {confirmLabel ?? label}
        </Button>
        <Button variant="ghost" onClick={() => setOpen(false)}>
          Cancel
        </Button>
      </div>
    </div>
  );
}

function subStatus(s: Subscription): { tone: "good" | "warn" | "bad" | "neutral"; text: string } {
  if (s.status === "canceled") return { tone: "neutral", text: "Canceled" };
  if (s.status === "past_due" || s.status === "unpaid" || s.status === "incomplete") return { tone: "bad", text: s.status.replace("_", " ") };
  if (s.cancel_at_period_end) return { tone: "warn", text: `Ends ${formatDate(s.current_period_end)}` };
  return { tone: "good", text: s.is_paid ? "Active · paid" : "Active · not billed" };
}

/** Subscription(s) per product + Change plan / Cancel; Stripe customer link. */
export function SubscriptionSection({ base, scope, onChanged }: { base: string; scope: "personal" | "organization"; onChanged: () => void }) {
  const [info, setInfo] = useState<BillingInfo | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [changing, setChanging] = useState<string | null>(null);
  const [planId, setPlanId] = useState("");
  const [quantity, setQuantity] = useState("");

  const load = useCallback(() => api.get<BillingInfo>(`${base}/billing`).then(setInfo), [base]);
  useEffect(() => {
    load();
  }, [load]);

  const after = async (msg: string) => {
    setNotice(msg);
    setChanging(null);
    await load();
    onChanged();
  };

  if (!info) return <Section id="subscription" title="Subscription"><p className="text-sm text-muted">Loading…</p></Section>;

  const productIds = new Set(info.subscriptions.map((s) => s.product_id));
  const rows: { productId: string; productName: string; sub: BillingInfo["subscriptions"][number] | null }[] = [
    ...info.subscriptions.map((s) => ({ productId: s.product_id, productName: s.product?.name ?? "Product", sub: s })),
    ...info.products.filter((p) => !productIds.has(p.id)).map((p) => ({ productId: p.id, productName: p.name, sub: null })),
  ];

  return (
    <Section
      id="subscription"
      title="Subscription"
      hint={scope === "organization" ? "Per product. Paying orgs change through Stripe as usual; others get the plan without billing (complimentary)." : "Paying users change through Stripe as usual; others get the plan without billing (complimentary)."}
      action={
        info.stripe_customer_url && (
          <a href={info.stripe_customer_url} target="_blank" rel="noreferrer" className="text-sm text-accent hover:underline">
            Open in Stripe ↗
          </a>
        )
      }
    >
      {notice && (
        <div className="mb-4">
          <Banner variant="success">{notice}</Banner>
        </div>
      )}
      <div className="divide-y divide-border">
        {rows.map(({ productId, productName, sub }) => {
          const st = sub ? subStatus(sub) : null;
          const plans = info.plans.filter((p) => p.product_id === productId);
          const live = sub && sub.status !== "canceled";
          return (
            <div key={productId} className="space-y-3 py-4 first:pt-0 last:pb-0">
              <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                  <p className="font-medium text-foreground">
                    {productName}
                    {st && <span className="ml-2 align-middle"><Pill tone={st.tone}>{st.text}</Pill></span>}
                  </p>
                  <p className="mt-0.5 text-sm text-muted tabular-nums">
                    {sub ? (
                      <>
                        {sub.plan.name} · {formatPlanPrice(sub.plan)}
                        {sub.quantity != null && ` · ${sub.quantity} seats`}
                        {sub.scheduled_quantity != null && ` (→ ${sub.scheduled_quantity} at renewal)`}
                        {sub.current_period_end && ` · period ends ${formatDate(sub.current_period_end)}`}
                      </>
                    ) : (
                      "No plan"
                    )}
                  </p>
                </div>
                <div className="flex flex-wrap gap-2">
                  {changing !== productId && (
                    <Button
                      variant="secondary"
                      onClick={() => {
                        setChanging(productId);
                        setPlanId(sub?.plan_id ?? plans[0]?.id ?? "");
                        setQuantity(sub?.quantity ? String(sub.quantity) : "");
                      }}
                    >
                      Change plan
                    </Button>
                  )}
                  {live && sub.is_paid && !sub.cancel_at_period_end && (
                    <ConfirmAction
                      label="Cancel at period end"
                      prompt={`${productName} stays active until ${formatDate(sub.current_period_end)}, then ends. No refund.`}
                      run={async (reason) => {
                        await api.post(`${base}/subscription/cancel`, { product_id: productId, when: "period_end", reason });
                        await after(`${productName} will end on ${formatDate(sub.current_period_end)}.`);
                      }}
                    />
                  )}
                  {live && (
                    <ConfirmAction
                      label="Cancel now"
                      variant="danger"
                      prompt={`${productName} ends immediately${sub.is_paid ? " in Stripe. No refund is issued automatically." : "."}`}
                      run={async (reason) => {
                        await api.post(`${base}/subscription/cancel`, { product_id: productId, when: "now", reason });
                        await after(`${productName} was canceled.`);
                      }}
                    />
                  )}
                </div>
              </div>
              {changing === productId && (
                <ChangePlan
                  plans={plans}
                  scope={scope}
                  planId={planId}
                  setPlanId={setPlanId}
                  quantity={quantity}
                  setQuantity={setQuantity}
                  paid={Boolean(sub?.is_paid)}
                  onCancel={() => setChanging(null)}
                  run={async (reason) => {
                    await api.put(`${base}/subscription`, { plan_id: planId, quantity: quantity ? Number(quantity) : null, reason });
                    await after("Plan updated.");
                  }}
                />
              )}
            </div>
          );
        })}
      </div>
    </Section>
  );
}

function ChangePlan({ plans, scope, planId, setPlanId, quantity, setQuantity, paid, onCancel, run }: {
  plans: Plan[];
  scope: "personal" | "organization";
  planId: string;
  setPlanId: (v: string) => void;
  quantity: string;
  setQuantity: (v: string) => void;
  paid: boolean;
  onCancel: () => void;
  run: (reason: string | null) => Promise<void>;
}) {
  const [reason, setReason] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const field = "rounded-lg border border-border bg-surface px-3 py-1.5 text-sm text-foreground focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent";
  return (
    <div className="space-y-2 rounded-xl border border-border p-3">
      <div className="flex flex-wrap gap-2">
        <select aria-label="Plan" value={planId} onChange={(e) => setPlanId(e.target.value)} className={field}>
          {plans.map((p) => (
            <option key={p.id} value={p.id}>
              {p.name} · {formatPlanPrice(p)}
            </option>
          ))}
        </select>
        {scope === "organization" && (
          <input aria-label="Seats" type="number" min={1} placeholder="Seats" value={quantity} onChange={(e) => setQuantity(e.target.value)} className={`${field} w-24`} />
        )}
        <input aria-label="Reason" placeholder="Reason (optional)" value={reason} onChange={(e) => setReason(e.target.value)} className={`${field} min-w-48 flex-1`} />
      </div>
      <p className="text-xs text-muted">
        {paid ? "Billed through Stripe: added seats and upgrades are charged to the customer (prorated); reductions and downgrades apply at renewal." : "Not billed: the plan is given without payment (complimentary)."}
      </p>
      {error && <p className="text-xs text-danger">{error}</p>}
      <div className="flex gap-2">
        <Button
          loading={busy}
          disabled={!planId}
          onClick={async () => {
            setBusy(true);
            setError(null);
            try {
              await run(reason.trim() || null);
            } catch (e) {
              setError(e instanceof ApiError ? (Object.values(e.errors)[0]?.[0] ?? e.message) : "That didn't work.");
            } finally {
              setBusy(false);
            }
          }}
        >
          Save plan
        </Button>
        <Button variant="ghost" onClick={onCancel}>
          Cancel
        </Button>
      </div>
    </div>
  );
}

/** Stripe invoices with hosted links. */
export function InvoicesSection({ base }: { base: string }) {
  const [data, setData] = useState<{ invoices: Invoice[]; stripe_configured: boolean; stripe_customer_url: string | null } | null>(null);
  useEffect(() => {
    api.get<typeof data>(`${base}/invoices`).then(setData).catch(() => setData({ invoices: [], stripe_configured: false, stripe_customer_url: null }));
  }, [base]);

  return (
    <Section
      id="invoices"
      title="Invoices"
      hint="From Stripe, newest first."
      action={
        data?.stripe_customer_url && (
          <a href={data.stripe_customer_url} target="_blank" rel="noreferrer" className="text-sm text-accent hover:underline">
            Open in Stripe ↗
          </a>
        )
      }
    >
      {!data ? (
        <p className="text-sm text-muted">Loading…</p>
      ) : !data.stripe_configured ? (
        <p className="text-sm text-muted">Stripe isn&apos;t configured.</p>
      ) : data.invoices.length === 0 ? (
        <p className="text-sm text-muted">No invoices yet.</p>
      ) : (
        <div className="overflow-x-auto">
          <table className="w-full min-w-[480px] text-sm">
            <thead className="text-left text-muted">
              <tr>
                <th className="pb-2 font-medium">Date</th>
                <th className="pb-2 font-medium">Number</th>
                <th className="pb-2 font-medium">Amount</th>
                <th className="pb-2 font-medium">Status</th>
                <th className="pb-2" />
              </tr>
            </thead>
            <tbody>
              {data.invoices.map((i) => (
                <tr key={i.id} className="border-t border-border">
                  <td className="py-2 text-foreground">{formatDate(new Date(i.created * 1000).toISOString())}</td>
                  <td className="py-2 text-muted">{i.number ?? "—"}</td>
                  <td className="py-2 text-foreground tabular-nums">{formatMoney(i.total, i.currency)}</td>
                  <td className="py-2">
                    <Pill tone={i.status === "paid" ? "good" : i.status === "open" ? "warn" : "neutral"}>{i.status ?? "—"}</Pill>
                  </td>
                  <td className="py-2 text-right">
                    {i.hosted_invoice_url && (
                      <a href={i.hosted_invoice_url} target="_blank" rel="noreferrer" className="text-accent hover:underline">
                        View ↗
                      </a>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </Section>
  );
}

/** "browser · os" from a user agent, good enough for a list. */
export function deviceOf(ua: string | null): string {
  if (!ua) return "Unknown device";
  const browser = /Edg\//.test(ua) ? "Edge" : /Chrome\//.test(ua) ? "Chrome" : /Firefox\//.test(ua) ? "Firefox" : /Safari\//.test(ua) ? "Safari" : "Browser";
  const os = /Mac OS X/.test(ua) ? "macOS" : /Windows/.test(ua) ? "Windows" : /Android/.test(ua) ? "Android" : /iPhone|iPad/.test(ua) ? "iOS" : /Linux/.test(ua) ? "Linux" : "";
  return os ? `${browser} · ${os}` : browser;
}

function short(v: unknown): string {
  if (v === null || v === undefined) return "—";
  if (typeof v === "object") return JSON.stringify(v);
  return String(v);
}

/** Before → after for the keys that changed. */
export function AuditDiff({ before, after }: { before: Record<string, unknown> | null; after: Record<string, unknown> | null }) {
  const keys = Array.from(new Set([...Object.keys(before ?? {}), ...Object.keys(after ?? {})]));
  const changed = keys.filter((k) => JSON.stringify(before?.[k]) !== JSON.stringify(after?.[k]));
  if (changed.length === 0) return null;
  return (
    <ul className="mt-1 space-y-0.5 text-xs">
      {changed.map((k) => (
        <li key={k} className="break-all">
          <span className="text-muted">{k}: </span>
          {before && k in before && <span className="text-danger line-through">{short(before[k])}</span>}
          {before && k in before && after && k in after && <span className="text-muted"> → </span>}
          {after && k in after && <span className="text-foreground">{short(after[k])}</span>}
        </li>
      ))}
    </ul>
  );
}

export function HistorySection({ entries, targetType, targetId }: { entries: AuditEntry[]; targetType: string; targetId: string }) {
  return (
    <Section
      id="history"
      title="History"
      hint="Admin actions on this account (latest 20)."
      action={
        <Link href={`/admin/audit?target_type=${targetType}&target_id=${targetId}`} className="text-sm text-accent hover:underline">
          Full log
        </Link>
      }
    >
      {entries.length === 0 ? (
        <p className="text-sm text-muted">No admin actions yet.</p>
      ) : (
        <ol className="divide-y divide-border">
          {entries.map((e) => (
            <li key={e.id} className="py-3 first:pt-0 last:pb-0">
              <div className="flex flex-wrap items-baseline justify-between gap-2 text-sm">
                <span className="font-medium text-foreground">{e.action}</span>
                <span className="text-xs text-muted">
                  {new Date(e.created_at).toLocaleString()} · {e.actor?.email ?? "system"}
                </span>
              </div>
              {e.reason && <p className="mt-0.5 text-sm text-muted">“{e.reason}”</p>}
              <AuditDiff before={e.before} after={e.after} />
            </li>
          ))}
        </ol>
      )}
    </Section>
  );
}
