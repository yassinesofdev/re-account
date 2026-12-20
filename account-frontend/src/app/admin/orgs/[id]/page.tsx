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
  type AuditEntry,
} from "@/components/AdminDetail";
import { Banner } from "@/components/ui";
import { api, ApiError } from "@/lib/api";
import { formatDate } from "@/lib/billing";
import type { AccountLabel } from "@/lib/types";

type Detail = {
  organization: {
    id: string;
    name: string;
    slug: string;
    label: AccountLabel | null;
    website: string | null;
    contact_email: string | null;
    phone: string | null;
    city: string | null;
    orn: string | null;
    timezone: string | null;
    created_at: string;
    member_count: number;
    suspended_at: string | null;
    suspended_reason: string | null;
    suspended_by: { id: string; email: string } | null;
  };
  members: { id: string; name: string; email: string; role: string; products: { id: string; name: string }[] }[];
  seats: { product: { id: string; name: string }; plan: { name: string } | null; used: number; limit: number | null }[];
  audit: AuditEntry[];
};

const SECTIONS = [
  { id: "overview", title: "Overview" },
  { id: "subscription", title: "Subscription" },
  { id: "members", title: "Members" },
  { id: "credits", title: "Credits" },
  { id: "invoices", title: "Invoices" },
  { id: "history", title: "History" },
];

export default function AdminOrgPage() {
  const { id } = useParams<{ id: string }>();
  const base = `/admin/orgs/${id}`;
  const [d, setD] = useState<Detail | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  const load = useCallback(
    () =>
      api
        .get<Detail>(base)
        .then(setD)
        .catch((e) => setError(e instanceof ApiError ? e.message : "Could not load this organization.")),
    [base],
  );
  useEffect(() => {
    load();
  }, [load]);

  const act = async (path: string, body: Record<string, unknown>, msg: string) => {
    const r = await api.post<Detail>(`${base}/${path}`, body);
    if (r && "organization" in r) setD(r);
    else await load();
    setNotice(msg);
  };

  if (error) return <Banner>{error}</Banner>;
  if (!d) return <p className="text-sm text-muted">Loading…</p>;
  const o = d.organization;

  return (
    <DetailLayout
      back={{ href: "/admin/orgs", label: "Organizations" }}
      title={o.name}
      subtitle={`/${o.slug} · ${o.member_count} member${o.member_count === 1 ? "" : "s"}`}
      badges={
        <>
          {o.suspended_at && <Pill tone="bad">Suspended</Pill>}
          {o.label && <Pill>{o.label === "partner" ? "Partner" : "Demo"}</Pill>}
        </>
      }
      sections={SECTIONS}
    >
      {notice && <Banner variant="success">{notice}</Banner>}

      <Section id="overview" title="Overview">
        {o.suspended_at && (
          <div className="mb-4">
            <Banner>
              Suspended {formatDate(o.suspended_at)}
              {o.suspended_by ? ` by ${o.suspended_by.email}` : ""}
              {o.suspended_reason ? `: “${o.suspended_reason}”` : ""}. Members can&apos;t use products in this organization; billing is unchanged.
            </Banner>
          </div>
        )}
        <Facts
          rows={[
            ["Created", formatDate(o.created_at)],
            ["Contact", o.contact_email],
            ["Website", o.website],
            ["Phone", o.phone],
            ["City", o.city],
            ["RERA ORN", o.orn],
            ["Label", <LabelSelect key="l" path={base} value={o.label} onSaved={(label) => setD({ ...d, organization: { ...o, label } })} />],
          ]}
        />
        <div className="mt-5 flex flex-wrap gap-2">
          {o.suspended_at ? (
            <ConfirmAction label="Reactivate" run={(reason) => act("reactivate", { reason }, "Organization reactivated.")} />
          ) : (
            <ConfirmAction
              label="Suspend"
              variant="danger"
              reasonRequired
              prompt="Members can't use products in this organization until reactivated. Billing isn't changed; cancel it below if needed."
              run={(reason) => act("suspend", { reason }, "Organization suspended.")}
            />
          )}
        </div>
      </Section>

      <SubscriptionSection base={base} scope="organization" onChanged={load} />

      <Section id="members" title="Members" hint={d.seats.map((s) => `${s.product.name}: ${s.used}/${s.limit ?? "∞"} seats`).join(" · ")}>
        <div className="overflow-x-auto">
          <table className="w-full min-w-[480px] text-sm">
            <thead className="text-left text-muted">
              <tr>
                <th className="pb-2 font-medium">Name</th>
                <th className="pb-2 font-medium">Role</th>
                <th className="pb-2 font-medium">Products</th>
              </tr>
            </thead>
            <tbody>
              {d.members.map((m) => (
                <tr key={m.id} className="border-t border-border">
                  <td className="py-2">
                    <Link href={`/admin/users/${m.id}`} className="text-foreground hover:underline">
                      {m.name}
                    </Link>
                    <span className="block text-xs text-muted">{m.email}</span>
                  </td>
                  <td className="py-2 capitalize text-muted">{m.role}</td>
                  <td className="py-2 text-muted">{m.products.length ? m.products.map((p) => p.name).join(", ") : "—"}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </Section>

      <CreditsSection path={`/admin/credits/orgs/${id}`} />

      <InvoicesSection base={base} />

      <HistorySection entries={d.audit} targetType="organization" targetId={id} />
    </DetailLayout>
  );
}
