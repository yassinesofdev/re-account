"use client";

import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import { useAuth } from "@/lib/auth-context";
import { setActiveContext } from "@/lib/context-storage";
import { homeRouteFor } from "@/lib/routing";
import { ThemeToggle } from "./ThemeToggle";

export function TopNav() {
  const { user, organizations, logout } = useAuth();
  const router = useRouter();
  const pathname = usePathname();
  // The switcher shows the page, not the last saved choice (owner 2026-12-04):
  // /orgs/{slug}… → that org (when the user is a member), everything else → Personal.
  const pageSlug = pathname.match(/^\/orgs\/([^/]+)/)?.[1];
  const contextId = organizations.find((o) => o.slug === pageSlug)?.id ?? "";

  function onContextChange(id: string) {
    const org = organizations.find((o) => o.id === id);

    if (org) {
      setActiveContext({ type: "org", orgId: org.id, slug: org.slug, name: org.name });
      router.push(`/orgs/${org.slug}`);
    } else {
      setActiveContext({ type: "personal" });
      router.push("/dashboard");
    }
  }

  if (!user) return null;

  return (
    <nav className="border-b border-border bg-surface">
      <div className="mx-auto flex max-w-5xl items-center justify-between px-4 py-3">
        <div className="flex items-center gap-6">
          {/* Super admins: home is the admin console (the customer pages send them there anyway). */}
          <Link href={homeRouteFor(user)} className="flex items-center gap-2 text-sm font-semibold text-foreground">
            <span className="inline-flex h-7 w-7 items-center justify-center rounded-lg bg-accent text-xs font-semibold text-on-accent">
              RE
            </span>
            RE-Account
          </Link>

          {/* Personal/org switching is for customers: those pages send super admins to /admin. */}
          {!user.is_super_admin && <select
            value={contextId}
            onChange={(e) => onContextChange(e.target.value)}
            className="rounded-lg border border-border bg-background px-2.5 py-1.5 text-sm text-foreground focus:border-accent focus:outline-none"
          >
            <option value="">Personal</option>
            {organizations.map((org) => (
              <option key={org.id} value={org.id}>
                {org.name}
              </option>
            ))}
          </select>}
        </div>

        <div className="flex items-center gap-4 text-sm">
          <ThemeToggle />
          {/* The way back to the admin console from the super admin's own pages (/profile…). */}
          {user.is_super_admin && (
            <Link
              href="/admin"
              className="rounded-full border border-border px-3 py-1 font-medium text-foreground hover:bg-surface-hover"
            >
              Admin console
            </Link>
          )}
          <Link href="/profile" className="text-muted hover:text-foreground">
            {user.name}
          </Link>
          <button onClick={() => logout()} className="text-muted hover:text-foreground">
            Log out
          </button>
        </div>
      </div>
    </nav>
  );
}
