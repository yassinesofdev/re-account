"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { useAuth } from "@/lib/auth-context";
import { ThemeToggle } from "./ThemeToggle";

export function AdminNav() {
  const { user, logout } = useAuth();
  const pathname = usePathname();

  const links = [
    { href: "/admin", label: "Overview" },
    { href: "/admin/users", label: "Users" },
    { href: "/admin/orgs", label: "Organizations" },
    { href: "/admin/products", label: "Products" },
    { href: "/admin/credits", label: "Credits" },
    { href: "/admin/coupons", label: "Coupons" },
    { href: "/admin/tax", label: "Tax" },
    { href: "/admin/audit", label: "Audit" },
    { href: "/admin/security", label: "Security" },
  ];

  if (!user) return null;

  return (
    <nav className="border-b border-border bg-surface">
      <div className="mx-auto flex max-w-5xl items-center justify-between px-4 py-3">
        <div className="flex items-center gap-6">
          <Link href="/admin" className="flex shrink-0 items-center gap-2 whitespace-nowrap text-sm font-semibold text-foreground">
            <span className="inline-flex h-7 w-7 items-center justify-center rounded-lg bg-accent text-xs font-semibold text-on-accent">
              RE
            </span>
            RE-Account
            <span className="rounded-full border border-border px-2 py-0.5 text-xs font-normal text-muted">
              Admin
            </span>
          </Link>

          <div className="flex flex-wrap gap-x-4 gap-y-1 text-sm">
            {links.map((link) => (
              <Link
                key={link.href}
                href={link.href}
                className={
                  pathname === link.href || (link.href !== "/admin" && pathname.startsWith(`${link.href}/`)) ? "font-medium text-foreground" : "text-muted hover:text-foreground"
                }
              >
                {link.label}
              </Link>
            ))}
          </div>
        </div>

        <div className="flex shrink-0 items-center gap-4 whitespace-nowrap text-sm">
          <ThemeToggle />
          {/* The admin's own account (personal profile, password, email). The name shows when there is room. */}
          <Link href="/profile" className="text-muted hover:text-foreground" title={user.name}>
            My profile<span className="hidden xl:inline"> · {user.name}</span>
          </Link>
          <button onClick={() => logout()} className="text-muted hover:text-foreground">
            Log out
          </button>
        </div>
      </div>
    </nav>
  );
}
