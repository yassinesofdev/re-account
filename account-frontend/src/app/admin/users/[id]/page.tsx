"use client";

import Link from "next/link";
import { useParams } from "next/navigation";
import { useCallback, useEffect, useState } from "react";
import { LabelSelect } from "@/components/AdminAccountTools";
import { CreditsSection } from "@/components/AdminCredits";
import {
  ConfirmAction,
  DetailLayout,
  Facts,
  HistorySection,
  InvoicesSection,
  Pill,
  Section,
  SubscriptionSection,
  deviceOf,
  type AdminSession,
  type AuditEntry,
} from "@/components/AdminDetail";
import { Banner, Button } from "@/components/ui";
import { api, ApiError } from "@/lib/api";
import { formatDate } from "@/lib/billing";
import type { AccountLabel } from "@/lib/types";

type Detail = {
  user: {
    id: string;
    name: string;
    email: string;
    avatar_url: string | null;
    timezone: string | null;
    label: AccountLabel | null;
    is_super_admin: boolean;
    email_verified_at: string | null;
    created_at: string;
    suspended_at: string | null;
    suspended_reason: string | null;
    suspended_by: { id: string; email: string } | null;
  };
  organizations: { id: string; name: string; slug: string; role: string }[];
  sessions: AdminSession[];
  audit: AuditEntry[];
};

const SECTIONS = [
  { id: "overview", title: "Overview" },
  { id: "subscription", title: "Subscription" },
  { id: "organizations", title: "Organizations" },
  { id: "credits", title: "Credits" },
  { id: "sessions", title: "Sessions" },
  { id: "invoices", title: "Invoices" },
  { id: "history", title: "History" },
];

export default function AdminUserPage() {
  const { id } = useParams<{ id: string }>();
  const base = `/admin/users/${id}`;
  const [d, setD] = useState<Detail | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  const load = useCallback(
    () =>
      api
        .get<Detail>(base)
        .then(setD)
        .catch((e) => setError(e instanceof ApiError ? e.message : "Could not load this user.")),
    [base],
  );
  useEffect(() => {
    load();
  }, [load]);

  const act = async (path: string, body: Record<string, unknown>, msg: string) => {
    const r = await api.post<Detail>(`${base}/${path}`, body);
    if (r && "user" in r) setD(r);
    else await load();
    setNotice(msg);
  };

  if (error) return <Banner>{error}</Banner>;
  if (!d) return <p className="text-sm text-muted">Loading…</p>;
  const u = d.user;
  const active = d.sessions.filter((s) => !s.revoked_at);

  return (
    <DetailLayout
      back={{ href: "/admin/users", label: "Users" }}
      title={u.name}
      subtitle={u.email}
      badges={
        <>
          {u.is_super_admin && <Pill>super admin</Pill>}
          {u.suspended_at && <Pill tone="bad">Suspended</Pill>}
          {u.label && <Pill>{u.label === "partner" ? "Partner" : "Demo"}</Pill>}
        </>
      }
      sections={SECTIONS}
    >
      {notice && <Banner variant="success">{notice}</Banner>}

      <Section id="overview" title="Overview">
        {u.suspended_at && (
          <div className="mb-4">
            <Banner>
              Suspended {formatDate(u.suspended_at)}
              {u.suspended_by ? ` by ${u.suspended_by.email}` : ""}
              {u.suspended_reason ? `: “${u.suspended_reason}”` : ""}. They can&apos;t sign in and products refuse them.
            </Banner>
          </div>
        )}
        <Facts
          rows={[
            ["Email", u.email],
            [
              "Email verified",
              u.email_verified_at ? formatDate(u.email_verified_at) : <span className="text-danger">Not verified</span>,
            ],
            ["Joined", formatDate(u.created_at)],
            ["Timezone", u.timezone],
            ["Label", <LabelSelect key="l" path={base} value={u.label} onSaved={(label) => setD({ ...d, user: { ...u, label } })} />],
          ]}
        />
        <div className="mt-5 flex flex-wrap items-start gap-2">
          {!u.email_verified_at && (
            <>
              <Button variant="secondary" onClick={() => act("verification/resend", {}, "Verification email sent.").catch(() => setNotice(null))}>
                Resend verification
              </Button>
              <ConfirmAction label="Mark verified" run={(reason) => act("verification/mark-verified", { reason }, "Email marked as verified.")} />
            </>
          )}
          {!u.is_super_admin &&
            (u.suspended_at ? (
              <ConfirmAction label="Reactivate" run={(reason) => act("reactivate", { reason }, "User reactivated.")} />
            ) : (
              <ConfirmAction
                label="Suspend"
                variant="danger"
                reasonRequired
                prompt="They're signed out everywhere and can't sign in or use products until reactivated. Billing isn't changed."
                run={(reason) => act("suspend", { reason }, "User suspended and signed out everywhere.")}
              />
            ))}
        </div>
      </Section>

      <SubscriptionSection base={base} scope="personal" onChanged={load} />

      <Section id="organizations" title="Organizations">
        {d.organizations.length === 0 ? (
          <p className="text-sm text-muted">Not in any organization.</p>
        ) : (
          <ul className="divide-y divide-border text-sm">
            {d.organizations.map((o) => (
              <li key={o.id} className="flex items-center justify-between py-2 first:pt-0 last:pb-0">
                <Link href={`/admin/orgs/${o.id}`} className="text-foreground hover:underline">
                  {o.name}
                </Link>
                <span className="capitalize text-muted">{o.role}</span>
              </li>
            ))}
          </ul>
        )}
      </Section>

      <CreditsSection path={`/admin/credits/users/${id}`} />

      <Section
        id="sessions"
        title="Sessions"
        hint={`${active.length} active. Products sign out within their check interval.`}
        action={
          active.length > 0 && (
            <ConfirmAction label="Sign out all devices" run={(reason) => act("sign-out-all", { reason }, "Signed out of every device.")} />
          )
        }
      >
        {d.sessions.length === 0 ? (
          <p className="text-sm text-muted">No sessions.</p>
        ) : (
          <ul className="divide-y divide-border text-sm">
            {d.sessions.map((s) => (
              <li key={s.id} className="flex flex-wrap items-baseline justify-between gap-2 py-2 first:pt-0 last:pb-0">
                <span className="text-foreground">
                  {deviceOf(s.user_agent)} <span className="text-muted">· {s.ip ?? "—"}</span>
                </span>
                <span className="text-xs text-muted">
                  {s.revoked_at ? `Ended ${formatDate(s.revoked_at)}${s.revoked_reason ? ` (${s.revoked_reason})` : ""}` : `Last seen ${formatDate(s.last_seen_at ?? s.created_at)}`}
                </span>
              </li>
            ))}
          </ul>
        )}
      </Section>

      <InvoicesSection base={base} />

      <HistorySection entries={d.audit} targetType="user" targetId={id} />
    </DetailLayout>
  );
}
