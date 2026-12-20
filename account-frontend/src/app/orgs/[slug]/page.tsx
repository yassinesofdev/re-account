"use client";

import { notFound as nextNotFound, useParams } from "next/navigation";
import { OrgTabs } from "@/components/OrgTabs";
import { RequireAuth } from "@/components/RouteGuard";
import { TopNav } from "@/components/TopNav";
import { AnchorButton, Card, LinkButton } from "@/components/ui";
import { orgHost } from "@/lib/tenant";
import { useOrg } from "@/lib/useOrg";

function OrgOverviewContent() {
  const { slug } = useParams<{ slug: string }>();
  const { organization, myRole, permissions, myProducts, loading, notFound } = useOrg(slug, "");

  if (notFound) nextNotFound();
  if (loading || !organization) return null;

  return (
    <div className="min-h-screen">
      <TopNav />
      <main className="mx-auto max-w-3xl px-4 py-10">
        <OrgTabs slug={slug} permissions={permissions} myRole={myRole} />

        <Card className="flex items-center gap-4">
          {organization.logo_url ? (
            // eslint-disable-next-line @next/next/no-img-element
            <img src={organization.logo_url} alt="" className="h-16 w-16 rounded-xl object-cover" />
          ) : (
            <div className="flex h-16 w-16 items-center justify-center rounded-xl bg-accent/20 text-lg font-semibold text-accent">
              {organization.name.slice(0, 2).toUpperCase()}
            </div>
          )}
          <div>
            <h1 className="text-xl font-semibold text-foreground">{organization.name}</h1>
            <p className="text-sm text-muted">
              {organization.member_count} member{organization.member_count === 1 ? "" : "s"} · {orgHost(organization.slug)}
            </p>
            {myRole && <p className="mt-1 text-xs uppercase tracking-wide text-muted">Your role: {myRole}</p>}
          </div>
        </Card>

        <section className="mt-6">
          <h2 className="mb-3 text-sm font-medium text-muted">Your products here</h2>
          {permissions.suspended ? (
            <Card className="text-sm text-muted">Products can&apos;t be opened while this organization is suspended.</Card>
          ) : myProducts.length === 0 ? (
            <Card className="flex flex-wrap items-center justify-between gap-3 text-sm text-muted">
              <span>
                {permissions.manage_product_access
                  ? "You don't have a seat for any product here yet."
                  : "No products assigned to you here yet. An owner or admin can give you a seat."}
              </span>
              {permissions.manage_product_access && (
                <LinkButton href={`/orgs/${slug}/members`}>Assign seats</LinkButton>
              )}
            </Card>
          ) : (
            <div className="grid gap-3 sm:grid-cols-2">
              {myProducts.map((p) => (
                <Card key={p.id} className="flex flex-col gap-3">
                  <div>
                    <p className="font-medium text-foreground">{p.name}</p>
                    {p.description && <p className="mt-0.5 text-sm text-muted">{p.description}</p>}
                  </div>
                  {p.app_url && (
                    <AnchorButton href={p.app_url} variant="primary" className="mt-auto self-start">
                      Open in {organization.name}
                    </AnchorButton>
                  )}
                </Card>
              ))}
            </div>
          )}
        </section>
      </main>
    </div>
  );
}

export default function OrgOverviewPage() {
  return (
    <RequireAuth>
      <OrgOverviewContent />
    </RequireAuth>
  );
}
