"use client";

import Link from "next/link";
import { RequireAuth } from "@/components/RouteGuard";
import { ProductStore, useStore } from "@/components/ProductStore";
import { TopNav } from "@/components/TopNav";
import { AnchorButton, Card, LinkButton } from "@/components/ui";
import { useAuth } from "@/lib/auth-context";
import { setActiveContext } from "@/lib/context-storage";

function DashboardContent() {
  const { user, organizations } = useAuth();
  const store = useStore();

  return (
    <div className="min-h-screen">
      <TopNav />
      <main className="mx-auto max-w-5xl px-4 py-10">
        <div className="mb-8 flex items-center justify-between">
          <div>
            <p className="text-sm text-muted">Signed in as</p>
            <h1 className="text-2xl font-semibold text-foreground">{user?.name}</h1>
          </div>
          <LinkButton href="/orgs/new" variant="primary">
            New organization
          </LinkButton>
        </div>

        <section className="mb-6">
          <h2 className="mb-3 text-sm font-medium text-muted">Personal</h2>
          <Card
            className="cursor-pointer transition-colors hover:bg-surface-hover"
            onClick={() => setActiveContext({ type: "personal" })}
          >
            <p className="font-medium text-foreground">{user?.name}</p>
            <p className="text-sm text-muted">{user?.email}</p>
          </Card>
        </section>

        <section className="mb-6">
          <h2 className="mb-1 text-sm font-medium text-muted">Products</h2>
          <p className="mb-3 text-sm text-muted">
            Your account is free and always yours. Buy a product as a solo user, or use it through an organization.
          </p>
          <ProductStore products={store.products} reload={store.reload} />
        </section>

        <section>
          <h2 className="mb-3 text-sm font-medium text-muted">Organizations</h2>
          {organizations.length === 0 ? (
            <Card className="text-center text-sm text-muted">
              You&apos;re not part of any organization yet.
            </Card>
          ) : (
            <div className="grid gap-3 sm:grid-cols-2">
              {organizations.map((org) => {
                const place = store.organizations?.find((o) => o.id === org.id);
                return (
                  <Card key={org.id} className="flex flex-col gap-3">
                    <Link
                      href={`/orgs/${org.slug}`}
                      onClick={() => setActiveContext({ type: "org", orgId: org.id, slug: org.slug, name: org.name })}
                      className="-m-2 flex items-center gap-3 rounded-xl p-2 transition-colors hover:bg-surface-hover"
                    >
                      {org.logo_url ? (
                        // eslint-disable-next-line @next/next/no-img-element
                        <img src={org.logo_url} alt="" className="h-10 w-10 rounded-lg object-cover" />
                      ) : (
                        <div className="flex h-10 w-10 items-center justify-center rounded-lg bg-accent/20 text-sm font-semibold text-accent">
                          {org.name.slice(0, 2).toUpperCase()}
                        </div>
                      )}
                      <div className="min-w-0">
                        <p className="truncate font-medium text-foreground">{org.name}</p>
                        <p className="text-sm text-muted">
                          {org.member_count ?? 1} member{(org.member_count ?? 1) === 1 ? "" : "s"}
                        </p>
                      </div>
                    </Link>

                    {place === undefined ? (
                      <div className="h-9 animate-pulse rounded-lg bg-surface-hover" aria-hidden />
                    ) : place.suspended ? (
                      <p className="border-t border-border pt-3 text-sm text-muted">
                        Suspended · products can&apos;t be opened here for now.
                      </p>
                    ) : place.products.length === 0 ? (
                      <p className="border-t border-border pt-3 text-sm text-muted">
                        No products assigned to you here yet. An owner or admin can give you a seat.
                      </p>
                    ) : (
                      <ul className="divide-y divide-border border-t border-border">
                        {place.products.map((p) => (
                          <li key={p.id} className="flex items-center justify-between gap-3 pb-1 pt-2 first:pt-3">
                            <span className="text-sm font-medium text-foreground">{p.name}</span>
                            {p.app_url && (
                              <AnchorButton href={p.app_url} className="px-3 py-1.5">
                                Open
                              </AnchorButton>
                            )}
                          </li>
                        ))}
                      </ul>
                    )}
                  </Card>
                );
              })}
            </div>
          )}
        </section>
      </main>
    </div>
  );
}

export default function DashboardPage() {
  return (
    <RequireAuth>
      <DashboardContent />
    </RequireAuth>
  );
}
