"use client";

import { useEffect, useState } from "react";
import { Button, Card, Input } from "@/components/ui";
import { ApiError, api } from "@/lib/api";
import type { CreditLedgerEntry, CreditWallet, CreditWalletKind, Paginated } from "@/lib/types";
import { ProductFilter } from "@/components/Credits";
import { CreditsTabs, Segmented, formatCredits } from "../shared";

type Kind = "" | CreditWalletKind;
type Detail = { title: string; owner: { type: "org" | "user"; id: string }; wallets: CreditWallet[]; ledger: CreditLedgerEntry[] };

const KIND_LABEL: Record<CreditWalletKind, string> = { org: "Org pool", seat: "Seat", personal: "Personal" };

function owner(w: CreditWallet): string {
  if (w.kind === "org") return w.org?.name ?? "—";
  if (w.kind === "seat") return `${w.user?.name ?? "—"} · ${w.org?.name ?? ""}`;
  return w.user?.name ?? "—";
}

function Amount({ n }: { n: number }) {
  return <span className={`tabular-nums ${n < 0 ? "text-danger" : "text-foreground"}`}>{formatCredits(n)}</span>;
}

/** Super admin → Credits → Balances: read-only wallets and their ledger. */
export default function AdminCreditBalancesPage() {
  const [kind, setKind] = useState<Kind>("");
  const [q, setQ] = useState("");
  const [query, setQuery] = useState("");
  const [page, setPage] = useState(1);
  const [result, setResult] = useState<(Paginated<CreditWallet> & { credit_period: string }) | null>(null);
  const [detail, setDetail] = useState<Detail | null>(null);
  const [productFilter, setProductFilter] = useState("");

  useEffect(() => {
    const t = setTimeout(() => setQuery(q.trim()), 250);
    return () => clearTimeout(t);
  }, [q]);

  useEffect(() => {
    const params = new URLSearchParams({ page: String(page) });
    if (kind) params.set("kind", kind);
    if (query) params.set("q", query);
    api.get<Paginated<CreditWallet> & { credit_period: string }>(`/admin/credits/wallets?${params}`).then(setResult);
  }, [kind, query, page]);

  async function open(w: CreditWallet) {
    setProductFilter("");
    if (w.kind === "personal" && w.user) {
      const r = await api.get<{ user: { name: string; email: string }; wallets: CreditWallet[]; ledger: CreditLedgerEntry[] }>(
        `/admin/credits/users/${w.user.id}`,
      );
      setDetail({ title: `${r.user.name} (${r.user.email})`, owner: { type: "user", id: w.user.id }, wallets: r.wallets, ledger: r.ledger });
    } else if (w.org) {
      const r = await api.get<{ org: { name: string }; wallets: CreditWallet[]; ledger: CreditLedgerEntry[] }>(`/admin/credits/orgs/${w.org.id}`);
      setDetail({ title: r.org.name, owner: { type: "org", id: w.org.id }, wallets: r.wallets, ledger: r.ledger });
    }
  }

  const walletName = (id: string) => {
    const w = detail?.wallets.find((x) => x.id === id);
    return w ? (w.kind === "seat" ? `Seat · ${w.user?.name ?? w.org?.name ?? ""}` : KIND_LABEL[w.kind]) : "—";
  };

  return (
    <div>
      <CreditsTabs />

      <div className="mb-4 flex flex-wrap items-center gap-3">
        <Segmented<Kind>
          value={kind}
          onChange={(v) => {
            setKind(v);
            setPage(1);
          }}
          options={[
            { value: "", label: "All" },
            { value: "org", label: "Org pools" },
            { value: "seat", label: "Seats" },
            { value: "personal", label: "Personal" },
          ]}
        />
        <Input
          aria-label="Search"
          placeholder="Search org, name or email"
          className="max-w-xs rounded-full"
          value={q}
          onChange={(e) => {
            setQ(e.target.value);
            setPage(1);
          }}
        />
        {result && (
          <span className="ml-auto text-sm text-muted">
            Credit month: {result.credit_period === "calendar" ? "calendar month" : "billing date"}
          </span>
        )}
      </div>

      <Card className="overflow-x-auto p-0">
        <table className="w-full text-sm">
          <thead className="border-b border-border text-left text-muted">
            <tr>
              <th className="px-4 py-2 font-medium">Owner</th>
              <th className="px-4 py-2 font-medium">Wallet</th>
              <th className="px-4 py-2 font-medium">Period</th>
              <th className="px-4 py-2 text-right font-medium">Included</th>
              <th className="px-4 py-2 text-right font-medium">Purchased</th>
              <th className="px-4 py-2 text-right font-medium">Balance</th>
            </tr>
          </thead>
          <tbody>
            {result?.data.map((w) => (
              <tr key={w.id} onClick={() => open(w)} className="cursor-pointer border-b border-border last:border-0 hover:bg-surface-hover">
                <td className="px-4 py-3 text-foreground">{owner(w)}</td>
                <td className="px-4 py-3 text-muted">{KIND_LABEL[w.kind]}</td>
                <td className="px-4 py-3 text-muted tabular-nums">{w.period ?? "—"}</td>
                <td className="px-4 py-3 text-right">
                  <Amount n={w.included_balance} />
                </td>
                <td className="px-4 py-3 text-right">
                  <Amount n={w.purchased_balance} />
                </td>
                <td className="px-4 py-3 text-right font-semibold">
                  <Amount n={w.balance} />
                </td>
              </tr>
            ))}
            {!result &&
              [0, 1, 2].map((i) => (
                <tr key={i}>
                  <td colSpan={6} className="px-4 py-3">
                    <div className="h-4 animate-pulse rounded bg-surface-hover" />
                  </td>
                </tr>
              ))}
            {result && result.data.length === 0 && (
              <tr>
                <td colSpan={6} className="px-4 py-8 text-center text-muted">
                  No wallets yet. They appear after the first monthly grant or product call.
                </td>
              </tr>
            )}
          </tbody>
        </table>
      </Card>

      {result && result.last_page > 1 && (
        <div className="mt-4 flex items-center justify-between text-sm">
          <Button variant="secondary" disabled={page <= 1} onClick={() => setPage((p) => p - 1)}>
            Previous
          </Button>
          <span className="text-muted">
            Page {result.current_page} of {result.last_page}
          </span>
          <Button variant="secondary" disabled={page >= result.last_page} onClick={() => setPage((p) => p + 1)}>
            Next
          </Button>
        </div>
      )}

      {detail && (
        <Card className="mt-6">
          <div className="mb-4 flex items-center justify-between gap-4">
            <h2 className="text-base font-semibold text-foreground">{detail.title}</h2>
            <Button variant="ghost" onClick={() => setDetail(null)}>
              Close
            </Button>
          </div>
          <div className="mb-6 flex flex-wrap gap-6">
            {detail.wallets.map((w) => (
              <div key={w.id}>
                <p className="text-2xl font-semibold">
                  <Amount n={w.balance} />
                </p>
                <p className="text-sm text-muted">{w.kind === "seat" ? `Seat · ${w.user?.name ?? w.org?.name ?? ""}` : KIND_LABEL[w.kind]}</p>
              </div>
            ))}
          </div>
          <AdjustForm detail={detail} onDone={setDetail} />
          <ProductFilter
            products={[...new Set(detail.ledger.map((e) => e.product?.name).filter((p): p is string => Boolean(p)))].sort()}
            value={productFilter}
            onChange={setProductFilter}
          />
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="border-b border-border text-left text-muted">
                <tr>
                  <th className="py-2 pr-4 font-medium">When</th>
                  <th className="py-2 pr-4 font-medium">Wallet</th>
                  <th className="py-2 pr-4 font-medium">Type</th>
                  <th className="py-2 pr-4 font-medium">By</th>
                  <th className="py-2 pr-4 text-right font-medium">Amount</th>
                  <th className="py-2 text-right font-medium">Balance after</th>
                </tr>
              </thead>
              <tbody>
                {detail.ledger.filter((e) => !productFilter || e.product?.name === productFilter).map((e) => (
                  <tr key={e.id} className="border-b border-border last:border-0">
                    <td className="py-2 pr-4 text-muted tabular-nums">{new Date(e.created_at).toLocaleString()}</td>
                    <td className="py-2 pr-4 text-muted">{walletName(e.wallet_id)}</td>
                    <td className="py-2 pr-4 text-foreground">
                      {e.type}
                      {e.product && <span className="ml-1 text-muted">· {e.product.name}</span>}
                      {(e.meter_label || typeof e.meta?.meter === "string") && (
                        <span className="ml-1 text-muted">· {e.meter_label ?? String(e.meta?.meter)}</span>
                      )}
                      {e.period && <span className="ml-1 text-muted">· {e.period}</span>}
                      {typeof e.meta?.reason === "string" && (
                        <span className="ml-1 text-muted">
                          · “{e.meta.reason}”{typeof e.meta.by_name === "string" ? ` by ${e.meta.by_name}` : ""}
                        </span>
                      )}
                    </td>
                    <td className="py-2 pr-4 text-muted">{e.user?.name ?? "—"}</td>
                    <td className="py-2 pr-4 text-right">
                      <Amount n={e.amount} />
                    </td>
                    <td className="py-2 text-right">
                      <Amount n={e.balance_after} />
                    </td>
                  </tr>
                ))}
                {detail.ledger.length === 0 && (
                  <tr>
                    <td colSpan={6} className="py-6 text-center text-muted">
                      No movements yet.
                    </td>
                  </tr>
                )}
              </tbody>
            </table>
          </div>
        </Card>
      )}
    </div>
  );
}

/** Super-admin manual adjustment (grant or deduct, with a reason) on the org pool or solo wallet. */
function AdjustForm({ detail, onDone }: { detail: Detail; onDone: (d: Detail) => void }) {
  const [amount, setAmount] = useState("");
  const [reason, setReason] = useState("");
  const [saving, setSaving] = useState(false);
  const [errors, setErrors] = useState<Record<string, string[]>>({});

  async function submit(e: React.FormEvent) {
    e.preventDefault();
    setSaving(true);
    setErrors({});
    try {
      const r = await api.post<{ wallets: CreditWallet[]; ledger: CreditLedgerEntry[] }>("/admin/credits/adjust", {
        owner_type: detail.owner.type,
        owner_id: detail.owner.id,
        amount: Number(amount),
        reason,
      });
      onDone({ ...detail, wallets: r.wallets, ledger: r.ledger });
      setAmount("");
      setReason("");
    } catch (err) {
      if (err instanceof ApiError) setErrors(Object.keys(err.errors).length ? err.errors : { amount: [err.message] });
    } finally {
      setSaving(false);
    }
  }

  return (
    <form onSubmit={submit} className="mb-6 rounded-xl border border-border p-4">
      <p className="mb-3 text-sm font-medium text-foreground">
        Adjust {detail.owner.type === "org" ? "the org pool" : "this personal wallet"}
      </p>
      <div className="flex flex-wrap items-start gap-3">
        <div className="w-36">
          <Input aria-label="Amount" type="number" step="any" placeholder="+500 or -200" value={amount} onChange={(e) => setAmount(e.target.value)} />
          {errors.amount && <p className="mt-1 text-xs text-danger">{errors.amount[0]}</p>}
        </div>
        <div className="min-w-56 flex-1">
          <Input aria-label="Reason" placeholder="Reason (shown in the history)" value={reason} onChange={(e) => setReason(e.target.value)} />
          {errors.reason && <p className="mt-1 text-xs text-danger">{errors.reason[0]}</p>}
        </div>
        <Button type="submit" variant="secondary" loading={saving} disabled={!amount || !reason}>
          Apply
        </Button>
      </div>
      <p className="mt-2 text-xs text-muted">A positive amount adds purchased credits (the expiry setting applies); a negative one deducts, purchased credits first.</p>
    </form>
  );
}
