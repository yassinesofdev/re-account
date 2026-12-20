"use client";

import Link from "next/link";
import { useSearchParams } from "next/navigation";
import { Suspense, useEffect, useState } from "react";
import { AuditDiff, type AuditEntry } from "@/components/AdminDetail";
import { Button, Card } from "@/components/ui";
import { api } from "@/lib/api";
import type { Paginated } from "@/lib/types";

const field =
  "rounded-full border border-border bg-surface px-3 py-1.5 text-sm text-foreground focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent";

const TARGETS = ["user", "organization", "subscription", "coupon", "plan", "product", "settings"];

function targetHref(e: AuditEntry): string | null {
  if (!e.target_id) return null;
  if (e.target_type === "user") return `/admin/users/${e.target_id}`;
  if (e.target_type === "organization") return `/admin/orgs/${e.target_id}`;
  return null;
}

function AuditContent() {
  const params = useSearchParams();
  const [action, setAction] = useState("");
  const [source, setSource] = useState("");
  const [targetType, setTargetType] = useState(params.get("target_type") ?? "");
  const [targetId, setTargetId] = useState(params.get("target_id") ?? "");
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");
  const [page, setPage] = useState(1);
  const [actions, setActions] = useState<string[]>([]);
  const [result, setResult] = useState<Paginated<AuditEntry> | null>(null);
  const [open, setOpen] = useState<string | null>(null);

  useEffect(() => {
    api.get<{ actions: string[] }>("/admin/audit/actions").then((r) => setActions(r.actions)).catch(() => setActions([]));
  }, []);

  useEffect(() => {
    const q = new URLSearchParams({ page: String(page) });
    if (action) q.set("action", action);
    if (source) q.set("source", source);
    if (targetType) q.set("target_type", targetType);
    if (targetId) q.set("target_id", targetId);
    if (from) q.set("from", from);
    if (to) q.set("to", to);
    api.get<Paginated<AuditEntry>>(`/admin/audit?${q}`).then(setResult);
  }, [action, source, targetType, targetId, from, to, page]);

  const domains = Array.from(new Set(actions.map((a) => `${a.split(".")[0]}.`)));
  const reset = <T,>(set: (v: T) => void) => (v: T) => {
    set(v);
    setPage(1);
  };

  return (
    <div>
      <h1 className="text-xl font-semibold text-foreground">Audit log</h1>
      <p className="mb-6 mt-1 text-sm text-muted">Every admin action, and every change org owners and admins make in their own organization, with what changed. Append-only.</p>

      <div className="mb-4 flex flex-wrap items-center gap-2">
        <select aria-label="Who" value={source} onChange={(e) => reset(setSource)(e.target.value)} className={field}>
          <option value="">Admins and customers</option>
          <option value="admin">Admin actions</option>
          <option value="customer">Customer org changes</option>
        </select>
        <select aria-label="Action" value={action} onChange={(e) => reset(setAction)(e.target.value)} className={field}>
          <option value="">All actions</option>
          {domains.map((d) => (
            <option key={d} value={d}>
              {d}*
            </option>
          ))}
          {actions.map((a) => (
            <option key={a} value={a}>
              {a}
            </option>
          ))}
        </select>
        <select aria-label="Target" value={targetType} onChange={(e) => reset(setTargetType)(e.target.value)} className={field}>
          <option value="">All targets</option>
          {TARGETS.map((t) => (
            <option key={t} value={t}>
              {t}
            </option>
          ))}
        </select>
        <input aria-label="From" type="date" value={from} onChange={(e) => reset(setFrom)(e.target.value)} className={field} />
        <span className="text-sm text-muted">to</span>
        <input aria-label="To" type="date" value={to} onChange={(e) => reset(setTo)(e.target.value)} className={field} />
        {targetId && (
          <button type="button" onClick={() => reset(setTargetId)("")} className="rounded-full border border-border px-3 py-1.5 text-sm text-muted hover:text-foreground">
            One account ✕
          </button>
        )}
      </div>

      <Card className="overflow-x-auto p-0">
        <table className="w-full min-w-[760px] text-sm">
          <thead className="border-b border-border text-left text-muted">
            <tr>
              <th className="px-4 py-2 font-medium">When</th>
              <th className="px-4 py-2 font-medium">Actor</th>
              <th className="px-4 py-2 font-medium">Action</th>
              <th className="px-4 py-2 font-medium">Target</th>
              <th className="px-4 py-2 font-medium">Reason</th>
            </tr>
          </thead>
          <tbody>
            {result?.data.map((e) => {
              const href = targetHref(e);
              const label = e.target_label ?? (e.target_id ? `${e.target_type} ${e.target_id.slice(0, 8)}` : e.target_type ?? "—");
              return (
                <tr key={e.id} className="cursor-pointer border-b border-border align-top last:border-0 hover:bg-surface-hover" onClick={() => setOpen(open === e.id ? null : e.id)}>
                  <td className="whitespace-nowrap px-4 py-3 text-muted">{new Date(e.created_at).toLocaleString()}</td>
                  <td className="px-4 py-3 text-foreground">{e.actor?.email ?? "system"}</td>
                  <td className="px-4 py-3">
                    <span className="font-medium text-foreground">{e.action}</span>
                    {e.source === "customer" && <span className="ml-2 rounded-full border border-border px-2 py-0.5 text-xs text-muted">customer</span>}
                    {open === e.id ? <AuditDiff before={e.before} after={e.after} /> : (e.before || e.after) && <span className="block text-xs text-muted">Show changes</span>}
                  </td>
                  <td className="px-4 py-3">
                    {href ? (
                      <Link href={href} onClick={(ev) => ev.stopPropagation()} className="text-foreground hover:underline">
                        {label}
                      </Link>
                    ) : (
                      <span className="text-muted">{label}</span>
                    )}
                  </td>
                  <td className="px-4 py-3 text-muted">{e.reason ?? "—"}</td>
                </tr>
              );
            })}
            {result && result.data.length === 0 && (
              <tr>
                <td colSpan={5} className="px-4 py-6 text-center text-muted">
                  Nothing logged for these filters.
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
            Page {result.current_page} of {result.last_page} · {result.total} total
          </span>
          <Button variant="secondary" disabled={page >= result.last_page} onClick={() => setPage((p) => p + 1)}>
            Next
          </Button>
        </div>
      )}
    </div>
  );
}

export default function AdminAuditPage() {
  return (
    <Suspense>
      <AuditContent />
    </Suspense>
  );
}
