"use client";

import { notFound as nextNotFound, useParams } from "next/navigation";
import { useCallback, useEffect, useState } from "react";
import { CreditStat, DailyChart, HistoryTable, MonthlyStrip, TopUp, UsageTable, formatCredits, formatDay } from "@/components/Credits";
import { OrgTabs } from "@/components/OrgTabs";
import { RequireAuth } from "@/components/RouteGuard";
import { TopNav } from "@/components/TopNav";
import { Banner, Button, Card, Input } from "@/components/ui";
import { ApiError, api } from "@/lib/api";
import type { OrgCreditsManagerView, OrgCreditsMemberView, OrgCreditsView } from "@/lib/types";
import { useOrg } from "@/lib/useOrg";

/**
 * Org credits (owner 2026-11-24): the owners' and admins' one place to see and control their AI
 * credits — balance and top-up, usage analytics, member limits (none by default), alerts, how the
 * plan's credits work, and history. Members see only their own balance.
 */
function OrgCreditsContent() {
  const { slug } = useParams<{ slug: string }>();
  const { organization, permissions, myRole, loading, notFound } = useOrg(slug, "");
  const [data, setData] = useState<OrgCreditsView | null>(null);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(() => {
    api
      .get<OrgCreditsView>(`/orgs/${slug}/credits`)
      .then(setData)
      .catch((e) => setError(e instanceof ApiError ? e.message : "Credits couldn't be loaded."));
  }, [slug]);
  useEffect(load, [load]);

  if (notFound) nextNotFound();
  if (loading || !organization) return null;

  return (
    <div className="min-h-screen">
      <TopNav />
      <main className={`mx-auto px-4 py-10 ${data?.view === "member" ? "max-w-3xl" : "max-w-5xl"}`}>
        <OrgTabs slug={slug} permissions={permissions} myRole={myRole} />
        {error && <Banner>{error}</Banner>}
        {!data && !error && (
          <div className="space-y-4">
            <div className="h-36 animate-pulse rounded-2xl bg-surface-hover" />
            <div className="h-56 animate-pulse rounded-2xl bg-surface-hover" />
          </div>
        )}
        {data?.view === "member" && <MemberView data={data} org={organization.name} />}
        {data?.view === "manager" && <ManagerView data={data} slug={slug} onChange={load} />}
      </main>
    </div>
  );
}

function MemberView({ data, org }: { data: OrgCreditsMemberView; org: string }) {
  const limit = data.pool_limit;
  return (
    <div className="space-y-6">
      <Card>
        <h1 className="text-base font-semibold text-foreground">Your credits in {org}</h1>
        <p className="mt-1 text-sm text-muted">
          This credit month: {formatDay(data.period_start)} – {formatDay(data.resets_at)}. Credits renew on {formatDay(data.resets_at)}.
        </p>
        <div className="mt-6 grid gap-6 sm:grid-cols-3">
          <CreditStat value={formatCredits(data.balance)} label="Available to you" negative={data.balance <= 0} />
          <CreditStat
            value={limit && limit.limit !== null ? (limit.limit === 0 ? "No pool access" : `Up to ${formatCredits(limit.limit)}`) : "No limit"}
            label={
              limit && limit.limit !== null && limit.limit > 0
                ? `Shared pool limit · ${formatCredits(limit.used)} used, ${formatCredits(limit.remaining ?? 0)} left`
                : `Shared pool limit · ${formatCredits(limit?.used ?? 0)} used from pool`
            }
          />
          <CreditStat value={formatCredits(data.used_this_period)} label="Used this month" />
        </div>
        {data.balance <= 0 && (
          <p className="mt-6 text-sm text-danger">You&apos;re out of credits. Ask an owner or admin of your organization for more.</p>
        )}
      </Card>
      <Card>
        <h2 className="text-base font-semibold text-foreground">Your usage</h2>
        <p className="mb-5 mt-1 text-sm text-muted">Only your own use of {org}&apos;s credits.</p>
        <DailyChart days={data.analytics.daily} />
        <MonthlyStrip months={data.analytics.monthly} />
      </Card>
      <Card>
        <h2 className="mb-3 text-base font-semibold text-foreground">Your history</h2>
        <HistoryTable rows={data.history} hideBalance />
      </Card>
    </div>
  );
}

const SECTIONS = [
  { id: "overview", title: "Overview" },
  { id: "usage", title: "Usage" },
  { id: "limits", title: "Member limits" },
  { id: "alerts", title: "Alerts" },
  { id: "plan", title: "Plan credits" },
  { id: "history", title: "History" },
] as const;

function ManagerView({ data, slug, onChange }: { data: OrgCreditsManagerView; slug: string; onChange: () => void }) {
  const seatsTotal = data.seats.reduce((s, w) => s + w.balance, 0);
  const perSeat = data.seat_credits_mode === "per_seat";
  const usedThisMonth = data.analytics.daily.reduce((s, d) => s + d.credits, 0);

  return (
    <div className="grid gap-8 lg:grid-cols-[10rem_1fr]">
      <nav aria-label="Credits sections" className="hidden lg:block">
        <ol className="sticky top-6 space-y-1 text-sm">
          {SECTIONS.map((s) => (
            <li key={s.id}>
              <a href={`#${s.id}`} className="block rounded-lg px-3 py-1.5 text-muted hover:bg-surface-hover hover:text-foreground">
                {s.title}
              </a>
            </li>
          ))}
        </ol>
      </nav>

      <div className="min-w-0 space-y-6">
        {/* Overview */}
        <Section id="overview">
          <div className="flex flex-wrap items-start justify-between gap-4">
            <div className="min-w-0 flex-1">
              <h1 className="text-base font-semibold text-foreground">Credits</h1>
              <p className="mt-1 text-sm text-muted">
                Credit month {formatDay(data.period_start)} – {formatDay(data.resets_at)}. Monthly plan credits renew on {formatDay(data.resets_at)}.
              </p>
            </div>
            <TopUp path={`/orgs/${slug}/credits/checkout`} onDone={onChange} />
          </div>
          <div className="mt-6 grid gap-6 sm:grid-cols-4">
            <CreditStat value={formatCredits(data.balance)} label="Available" negative={data.balance <= 0} />
            <CreditStat value={formatCredits(usedThisMonth)} label="Used this month" />
            <CreditStat value={formatCredits(data.pool.balance)} label="Shared pool" negative={data.pool.balance < 0} />
            {perSeat ? (
              <CreditStat value={formatCredits(seatsTotal)} label={`In ${data.seats.length} member seat${data.seats.length === 1 ? "" : "s"}`} negative={seatsTotal < 0} />
            ) : (
              <CreditStat value={formatCredits(data.pool.purchased)} label="Of which bought" />
            )}
          </div>
          {!data.enforced && <p className="mt-4 text-xs text-muted">Credits are counted but not enforced yet: nobody is blocked when they run out.</p>}
        </Section>

        {/* Usage */}
        <Section id="usage" title="Usage" hint="Credits used by your organization.">
          <DailyChart days={data.analytics.daily} />
          <MonthlyStrip months={data.analytics.monthly} />
          <div className="mt-6 grid gap-6 sm:grid-cols-2">
            <div>
              <h3 className="text-sm font-medium text-foreground">By member · this month</h3>
              <UsageTable rows={data.usage_by_member} by="member" empty="No credits used yet this month." />
            </div>
            <div>
              <h3 className="text-sm font-medium text-foreground">By product · this month</h3>
              <UsageTable rows={data.usage_by_product} by="product" empty="No credits used yet this month." />
            </div>
          </div>
        </Section>

        {/* Limits */}
        <MemberLimits data={data} slug={slug} onChange={onChange} />

        {/* Alerts */}
        <Alerts data={data} slug={slug} onChange={onChange} />

        {/* Plan credits */}
        <Section
          id="plan"
          title="Plan credits"
          hint={`${perSeat ? "Each member gets their own monthly seat credits, then uses the shared pool." : "Every seat's monthly credits go into the shared pool."} ${
            data.seat_credits_count === "seats_bought" ? "Every seat you pay for earns credits." : "Only seats with a member assigned earn credits."
          }`}
        >
          <div className="overflow-x-auto rounded-xl border border-border">
            <table className="w-full text-sm">
              <thead className="border-b border-border text-left text-muted">
                <tr>
                  <th className="px-4 py-2 font-medium">Product</th>
                  <th className="px-4 py-2 text-right font-medium">Seats bought</th>
                  <th className="px-4 py-2 text-right font-medium">Assigned</th>
                  <th className="px-4 py-2 text-right font-medium">Credits per seat / month</th>
                </tr>
              </thead>
              <tbody>
                {data.plans.map((p) => (
                  <tr key={p.plan.id} className="border-b border-border last:border-0">
                    <td className="px-4 py-3 text-foreground">
                      {p.product?.name} <span className="text-muted">· {p.plan.name}</span>
                    </td>
                    <td className="px-4 py-3 text-right tabular-nums text-foreground">{p.seats_bought ?? "—"}</td>
                    <td className="px-4 py-3 text-right tabular-nums text-foreground">{p.seats_assigned}</td>
                    <td className="px-4 py-3 text-right tabular-nums text-foreground">{formatCredits(p.credits_per_seat)}</td>
                  </tr>
                ))}
                {data.plans.length === 0 && (
                  <tr>
                    <td colSpan={4} className="px-4 py-6 text-center text-muted">
                      No active plan, so no monthly credits. Pick a plan in Settings.
                    </td>
                  </tr>
                )}
              </tbody>
            </table>
          </div>
        </Section>

        {/* History */}
        <Section id="history" title="History" hint="Every credit added or used, newest first.">
          <HistoryTable rows={data.history} showWallet />
        </Section>
      </div>
    </div>
  );
}

function Section({ id, title, hint, children }: { id: string; title?: string; hint?: string; children: React.ReactNode }) {
  return (
    <section id={id} className="scroll-mt-6">
      <Card>
        {title && <h2 className="text-base font-semibold text-foreground">{title}</h2>}
        {hint && <p className="mb-5 mt-1 text-sm text-muted">{hint}</p>}
        {children}
      </Card>
    </section>
  );
}

type LimitMode = "default" | "unlimited" | "limit" | "none";

function limitLabel(limit: number | null): string {
  return limit === null ? "No limit" : limit === 0 ? "No pool access" : `${formatCredits(limit)} / month`;
}

/**
 * Member limits: nobody is limited by default. Owners/admins can set one limit for every member
 * (the org default) and/or a different limit for specific people.
 */
function MemberLimits({ data, slug, onChange }: { data: OrgCreditsManagerView; slug: string; onChange: () => void }) {
  const orgLimit = data.settings.member_limit;
  const [defaultOn, setDefaultOn] = useState(orgLimit !== null);
  const [defaultAmount, setDefaultAmount] = useState(orgLimit !== null ? String(orgLimit) : "");
  const [savingDefault, setSavingDefault] = useState(false);
  const [defaultError, setDefaultError] = useState<string | null>(null);

  const [editing, setEditing] = useState<string | null>(null);
  const [mode, setMode] = useState<LimitMode>("default");
  const [amount, setAmount] = useState("");
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const defaultDirty = defaultOn ? Number(defaultAmount) !== orgLimit || defaultAmount === "" : orgLimit !== null;

  async function saveDefault() {
    setSavingDefault(true);
    setDefaultError(null);
    try {
      await api.put(`/orgs/${slug}/credits/settings`, { member_limit: defaultOn ? Number(defaultAmount) : null });
      onChange();
    } catch (e) {
      setDefaultError(e instanceof ApiError ? (e.fieldError("member_limit") ?? e.message) : "Couldn't save.");
    } finally {
      setSavingDefault(false);
    }
  }

  function edit(m: OrgCreditsManagerView["members"][number]) {
    const l = m.pool_limit;
    setEditing(m.user?.id ?? null);
    setMode(l.is_default ? "default" : l.limit === null ? "unlimited" : l.limit === 0 ? "none" : "limit");
    setAmount(l.limit && !l.is_default ? String(l.limit) : "");
    setError(null);
  }

  async function save(userId: string) {
    setSaving(true);
    setError(null);
    try {
      await api.put(`/orgs/${slug}/credits/limits/${userId}`, { mode, amount: mode === "limit" ? Number(amount) : null });
      setEditing(null);
      onChange();
    } catch (e) {
      setError(e instanceof ApiError ? (e.fieldError("amount") ?? e.message) : "Couldn't save the limit.");
    } finally {
      setSaving(false);
    }
  }

  return (
    <Section id="limits" title="Member limits" hint="By default nobody is limited: every member can use the shared credits freely. Set a limit for everyone, or for specific people.">
      {/* One limit for every member */}
      <div className="rounded-xl border border-border p-4">
        <p className="text-sm font-medium text-foreground">Limit for every member</p>
        <div className="mt-3 flex flex-wrap items-center gap-3">
          <label className="flex items-center gap-2 text-sm text-foreground">
            <input type="radio" name="org-limit" checked={!defaultOn} onChange={() => setDefaultOn(false)} />
            No limit
          </label>
          <label className="flex items-center gap-2 text-sm text-foreground">
            <input type="radio" name="org-limit" checked={defaultOn} onChange={() => setDefaultOn(true)} />
            Up to
          </label>
          <div className="w-28">
            <Input
              aria-label="Credits per member per month"
              type="number"
              min={0}
              className="tabular-nums"
              disabled={!defaultOn}
              value={defaultAmount}
              onChange={(e) => setDefaultAmount(e.target.value)}
            />
          </div>
          <span className="text-sm text-muted">credits per member / month</span>
          <Button variant="secondary" loading={savingDefault} disabled={!defaultDirty || (defaultOn && defaultAmount === "")} onClick={saveDefault}>
            Save
          </Button>
        </div>
        {defaultError && <p className="mt-2 text-xs text-danger">{defaultError}</p>}
        <p className="mt-2 text-xs text-muted">Applies to everyone without their own limit below. 0 = no access to the shared credits.</p>
      </div>

      {/* Per person */}
      <div className="mt-5 overflow-x-auto">
        <table className="w-full text-sm">
          <thead className="border-b border-border text-left text-muted">
            <tr>
              <th className="py-2 pr-4 font-medium">Member</th>
              <th className="py-2 pr-4 text-right font-medium">Used this month</th>
              <th className="py-2 pl-4 pr-4 font-medium">Shared pool limit</th>
              <th />
            </tr>
          </thead>
          <tbody>
            {data.members.map((m) => {
              const id = m.user?.id ?? "";
              const open = editing === id;
              const poolUsed = m.pool_limit.used;
              const cap = m.pool_limit.limit;
              return (
                <tr key={id} className="border-b border-border align-middle last:border-0">
                  <td className="py-3 pr-4">
                    <span className="text-foreground">{m.user?.name}</span> <span className="text-muted">· {m.role}</span>
                  </td>
                  <td className="py-3 pr-4 text-right tabular-nums text-foreground">{formatCredits(m.used_this_period)}</td>
                  <td className="py-3 pl-4 pr-4">
                    {open ? (
                      <div className="flex flex-wrap items-center gap-2">
                        <select
                          aria-label="Limit"
                          value={mode}
                          onChange={(e) => setMode(e.target.value as LimitMode)}
                          className="rounded-lg border border-border bg-surface px-2 py-1.5 text-sm text-foreground"
                        >
                          <option value="default">Same as everyone ({limitLabel(orgLimit)})</option>
                          <option value="unlimited">No limit</option>
                          <option value="limit">Own limit per month</option>
                          <option value="none">No access</option>
                        </select>
                        {mode === "limit" && (
                          <div className="w-28">
                            <Input aria-label="Credits per month" type="number" min={0} className="tabular-nums" value={amount} onChange={(e) => setAmount(e.target.value)} />
                          </div>
                        )}
                        {error && <p className="w-full text-xs text-danger">{error}</p>}
                      </div>
                    ) : (
                      <div className="max-w-xs">
                        <p className="text-foreground">
                          {cap === null ? "No limit" : cap === 0 ? "No pool access" : `Up to ${formatCredits(cap)}`}
                          <span className="text-muted">
                            {" "}
                            · {formatCredits(poolUsed)} used{cap === null ? " from pool" : ""}
                            {m.pool_limit.is_default && " · same as everyone"}
                          </span>
                        </p>
                        {cap !== null && cap > 0 && (
                          <div
                            className="mt-1.5 h-1.5 rounded-full bg-surface-hover"
                            role="meter"
                            aria-valuemin={0}
                            aria-valuemax={cap}
                            aria-valuenow={Math.min(poolUsed, cap)}
                            aria-label={`${formatCredits(poolUsed)} of ${formatCredits(cap)} pool credits used`}
                          >
                            <div
                              className={`h-1.5 rounded-full ${poolUsed >= cap ? "bg-danger" : "bg-accent"}`}
                              style={{ width: `${Math.min(100, Math.max(2, (poolUsed / cap) * 100))}%` }}
                            />
                          </div>
                        )}
                      </div>
                    )}
                  </td>
                  <td className="py-3 text-right">
                    {open ? (
                      <div className="flex justify-end gap-1">
                        <Button variant="ghost" onClick={() => setEditing(null)}>
                          Cancel
                        </Button>
                        <Button variant="secondary" loading={saving} onClick={() => save(id)}>
                          Save
                        </Button>
                      </div>
                    ) : (
                      <Button variant="ghost" onClick={() => edit(m)}>
                        Change
                      </Button>
                    )}
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>
    </Section>
  );
}

/** Usage alert emails to owners and admins at chosen % of the month's credits used. */
function Alerts({ data, slug, onChange }: { data: OrgCreditsManagerView; slug: string; onChange: () => void }) {
  const [text, setText] = useState(data.settings.alert_thresholds.join(", "));
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [saved, setSaved] = useState(false);

  const parsed = text
    .split(/[ ,]+/)
    .filter(Boolean)
    .map((v) => Number(v));
  const dirty = parsed.join(",") !== data.settings.alert_thresholds.join(",");

  async function put(value: number[] | null) {
    setSaving(true);
    setError(null);
    setSaved(false);
    try {
      const r = await api.put<{ settings: OrgCreditsManagerView["settings"] }>(`/orgs/${slug}/credits/settings`, { alert_thresholds: value });
      setText(r.settings.alert_thresholds.join(", "));
      setSaved(true);
      onChange();
    } catch (e) {
      setError(e instanceof ApiError ? (e.fieldError("alert_thresholds") ?? e.message) : "Couldn't save.");
    } finally {
      setSaving(false);
    }
  }

  return (
    <Section id="alerts" title="Alerts" hint="Emails to the organization's owners and admins when this much of the month's credits has been used. Each alert is sent once per credit month.">
      <div className="flex flex-wrap items-center gap-3">
        <div className="w-48">
          <Input aria-label="Alert at % used" placeholder="No alerts" value={text} onChange={(e) => { setText(e.target.value); setSaved(false); }} />
        </div>
        <span className="text-sm text-muted">% used</span>
        <Button variant="secondary" loading={saving} disabled={!dirty || parsed.some((n) => !Number.isFinite(n))} onClick={() => put(parsed)}>
          Save
        </Button>
        {data.settings.alert_thresholds_custom && (
          <Button variant="ghost" disabled={saving} onClick={() => put(null)}>
            Use the default
          </Button>
        )}
      </div>
      <p className="mt-2 text-xs text-muted">
        Comma-separated, e.g. 80, 100. Empty = no alerts. {data.settings.alert_thresholds_custom ? "Set by your organization." : "Currently the default."}
        {saved && " Saved."}
      </p>
      {error && <p className="mt-1 text-xs text-danger">{error}</p>}
    </Section>
  );
}

export default function OrgCreditsPage() {
  return (
    <RequireAuth>
      <OrgCreditsContent />
    </RequireAuth>
  );
}
