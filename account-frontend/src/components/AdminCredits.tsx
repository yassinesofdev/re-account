"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
import { api } from "@/lib/api";
import type { CreditWallet } from "@/lib/types";
import { Section } from "./AdminDetail";

const fmt = (n: number) => n.toLocaleString(undefined, { maximumFractionDigits: 2 });

/** Credits summary from the existing admin wallet endpoint, with a link to the wallet views. */
export function CreditsSection({ path }: { path: string }) {
  const [wallets, setWallets] = useState<CreditWallet[] | null>(null);
  useEffect(() => {
    api.get<{ wallets: CreditWallet[] }>(path).then((r) => setWallets(r.wallets)).catch(() => setWallets([]));
  }, [path]);

  return (
    <Section
      id="credits"
      title="Credits"
      hint="Current balances. Adjust and see the full ledger in Admin → Credits."
      action={
        <Link href="/admin/credits/balances" className="text-sm text-accent hover:underline">
          Wallets &amp; ledger
        </Link>
      }
    >
      {!wallets ? (
        <p className="text-sm text-muted">Loading…</p>
      ) : wallets.length === 0 ? (
        <p className="text-sm text-muted">No credit wallets yet.</p>
      ) : (
        <ul className="divide-y divide-border text-sm">
          {wallets.map((w) => (
            <li key={w.id} className="flex flex-wrap items-baseline justify-between gap-2 py-2 first:pt-0 last:pb-0">
              <span className="text-foreground">
                {w.kind === "org" ? "Organization pool" : w.kind === "seat" ? `Seat${w.user ? ` · ${w.user.name}` : ""}${w.org ? ` in ${w.org.name}` : ""}` : "Personal"}
              </span>
              <span className="tabular-nums text-foreground">
                {fmt(w.balance)} <span className="text-xs text-muted">({fmt(w.included_balance)} included · {fmt(w.purchased_balance)} bought)</span>
              </span>
            </li>
          ))}
        </ul>
      )}
    </Section>
  );
}
