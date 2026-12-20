"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { useState } from "react";
import { ApiError } from "@/lib/api";
import { openPortal } from "@/lib/billing";

/**
 * Org page tabs. Settings is only for people who can change it (OrganizationPolicy `update`:
 * owners and admins); pass `permissions` from useOrg. Unknown permissions = hidden.
 * A suspended org (permissions.suspended) is read-only: a banner says so, owners/admins can still
 * view Settings, and the owner can open the billing portal to pay what's outstanding.
 */
export function OrgTabs({
  slug,
  permissions,
  myRole,
}: {
  slug: string;
  permissions?: { update?: boolean; suspended?: boolean };
  myRole?: string | null;
}) {
  const pathname = usePathname();
  const suspended = !!permissions?.suspended;
  const manager = myRole === "owner" || myRole === "admin";

  const tabs = [
    { href: `/orgs/${slug}`, label: "Overview" },
    { href: `/orgs/${slug}/members`, label: "Members" },
    { href: `/orgs/${slug}/credits`, label: "Credits" },
    ...(permissions?.update || (suspended && manager) ? [{ href: `/orgs/${slug}/settings`, label: "Settings" }] : []),
  ];

  return (
    <>
      <div className="mb-6 flex gap-1 border-b border-border">
        {tabs.map((tab) => {
          const active = pathname === tab.href;
          return (
            <Link
              key={tab.href}
              href={tab.href}
              className={`border-b-2 px-3 py-2 text-sm font-medium transition-colors ${
                active ? "border-accent text-foreground" : "border-transparent text-muted hover:text-foreground"
              }`}
            >
              {tab.label}
            </Link>
          );
        })}
      </div>
      {suspended && <SuspendedBanner slug={slug} owner={myRole === "owner"} />}
    </>
  );
}

function SuspendedBanner({ slug, owner }: { slug: string; owner: boolean }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function portal() {
    setBusy(true);
    setError(null);
    try {
      await openPortal(`/orgs/${slug}/billing/portal`);
    } catch (e) {
      setError(e instanceof ApiError ? e.message : "The billing portal couldn't open.");
      setBusy(false);
    }
  }

  return (
    <div role="status" className="mb-6 rounded-2xl border border-danger/30 bg-danger-bg px-4 py-3 text-sm">
      <p className="font-medium text-foreground">This organization is suspended.</p>
      <p className="mt-0.5 text-muted">
        Everything is read-only: you can look around, but nothing can be changed. Contact support to restore it.
        {owner && " You can still open the billing portal to pay outstanding invoices."}
      </p>
      {owner && (
        <button
          type="button"
          onClick={portal}
          disabled={busy}
          className="mt-3 rounded-full border border-border bg-surface px-4 py-1.5 text-sm font-medium text-foreground hover:bg-surface-hover disabled:opacity-50"
        >
          {busy ? "Opening…" : "Open billing portal"}
        </button>
      )}
      {error && <p className="mt-2 text-xs text-danger">{error}</p>}
    </div>
  );
}
