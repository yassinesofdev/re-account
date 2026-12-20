"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
import { ApplyCoupon, LabelFilter, LabelSelect } from "@/components/AdminAccountTools";
import { Banner, Button, Card } from "@/components/ui";
import { api } from "@/lib/api";
import type { Organization, Paginated } from "@/lib/types";

export default function AdminOrgsPage() {
  const [page, setPage] = useState(1);
  const [result, setResult] = useState<Paginated<Organization> | null>(null);
  const [label, setLabel] = useState("");
  const [notice, setNotice] = useState<string | null>(null);

  useEffect(() => {
    api.get<Paginated<Organization>>(`/admin/orgs?page=${page}${label ? `&label=${label}` : ""}`).then(setResult);
  }, [page, label]);

  return (
    <div>
      <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
        <h1 className="text-xl font-semibold text-foreground">Organizations</h1>
        <LabelFilter
          value={label}
          onChange={(v) => {
            setLabel(v);
            setPage(1);
          }}
        />
      </div>
      {notice && (
        <div className="mb-4" role="status">
          <Banner variant="success">{notice}</Banner>
        </div>
      )}

      <Card className="p-0 overflow-hidden">
        <table className="w-full text-sm">
          <thead className="border-b border-border text-left text-muted">
            <tr>
              <th className="px-4 py-2 font-medium">Name</th>
              <th className="px-4 py-2 font-medium">Slug</th>
              <th className="px-4 py-2 font-medium">Members</th>
              <th className="px-4 py-2 font-medium">Created</th>
              <th className="px-4 py-2 font-medium">Label</th>
              <th className="px-4 py-2">
                <span className="sr-only">Actions</span>
              </th>
            </tr>
          </thead>
          <tbody>
            {result?.data.map((org) => (
              <tr key={org.id} className="border-b border-border last:border-0">
                <td className="px-4 py-3">
                  <Link href={`/admin/orgs/${org.id}`} className="text-foreground hover:underline">
                    {org.name}
                  </Link>
                  {org.suspended_at && <span className="ml-2 rounded-full bg-danger/10 px-2 py-0.5 text-xs text-danger">suspended</span>}
                </td>
                <td className="px-4 py-3 text-muted">/{org.slug}</td>
                <td className="px-4 py-3 text-muted">{org.member_count ?? "—"}</td>
                <td className="px-4 py-3 text-muted">{new Date(org.created_at).toLocaleDateString()}</td>
                <td className="px-4 py-3">
                  <LabelSelect
                    path={`/admin/orgs/${org.id}`}
                    value={org.label}
                    onSaved={(l) => setResult((r) => r && { ...r, data: r.data.map((o) => (o.id === org.id ? { ...o, label: l } : o)) })}
                  />
                </td>
                <td className="px-4 py-2 text-right">
                  <ApplyCoupon path={`/admin/orgs/${org.id}`} onDone={setNotice} />
                </td>
              </tr>
            ))}
            {result && result.data.length === 0 && (
              <tr>
                <td colSpan={6} className="px-4 py-6 text-center text-muted">
                  No organizations yet.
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
