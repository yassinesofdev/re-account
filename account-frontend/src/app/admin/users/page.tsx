"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
import { ApplyCoupon, LabelFilter, LabelSelect } from "@/components/AdminAccountTools";
import { SetPasswordDialog } from "@/components/SetPasswordDialog";
import { Banner, Button, Card } from "@/components/ui";
import { api } from "@/lib/api";
import { useAuth } from "@/lib/auth-context";
import type { Paginated, User } from "@/lib/types";

export default function AdminUsersPage() {
  const [page, setPage] = useState(1);
  const [result, setResult] = useState<Paginated<User> | null>(null);
  const { user: me } = useAuth();
  const [passwordFor, setPasswordFor] = useState<User | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [label, setLabel] = useState("");

  useEffect(() => {
    api.get<Paginated<User>>(`/admin/users?page=${page}${label ? `&label=${label}` : ""}`).then(setResult);
  }, [page, label]);

  return (
    <div>
      <div className="mb-6 flex flex-wrap items-center justify-between gap-3">
        <h1 className="text-xl font-semibold text-foreground">Users</h1>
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
              <th className="px-4 py-2 font-medium">Email</th>
              <th className="px-4 py-2 font-medium">Verified</th>
              <th className="px-4 py-2 font-medium">Joined</th>
              <th className="px-4 py-2 font-medium">Label</th>
              <th className="px-4 py-2 font-medium">
                <span className="sr-only">Actions</span>
              </th>
            </tr>
          </thead>
          <tbody>
            {result?.data.map((user) => (
              <tr key={user.id} className="border-b border-border last:border-0">
                <td className="px-4 py-3 text-foreground">
                  <Link href={`/admin/users/${user.id}`} className="hover:underline">
                    {user.name}
                  </Link>
                  {user.suspended_at && <span className="ml-2 rounded-full bg-danger/10 px-2 py-0.5 text-xs text-danger">suspended</span>}
                  {user.is_super_admin && (
                    <span className="ml-2 rounded-full border border-accent/40 px-2 py-0.5 text-xs text-accent">
                      admin
                    </span>
                  )}
                </td>
                <td className="px-4 py-3 text-muted">{user.email}</td>
                <td className="px-4 py-3 text-muted">{user.email_verified_at ? "Yes" : "No"}</td>
                <td className="px-4 py-3 text-muted">{new Date(user.created_at).toLocaleDateString()}</td>
                <td className="px-4 py-3">
                  <LabelSelect
                    path={`/admin/users/${user.id}`}
                    value={user.label}
                    onSaved={(l) => setResult((r) => r && { ...r, data: r.data.map((u) => (u.id === user.id ? { ...u, label: l } : u)) })}
                  />
                </td>
                <td className="px-4 py-2 text-right">
                  <div className="flex items-start justify-end gap-1">
                  {!user.is_super_admin && <ApplyCoupon path={`/admin/users/${user.id}`} onDone={setNotice} />}
                  {me?.id !== user.id && (
                    <Button
                      variant="ghost"
                      className="whitespace-nowrap"
                      onClick={() => {
                        setNotice(null);
                        setPasswordFor(user);
                      }}
                    >
                      Set password
                    </Button>
                  )}
                  </div>
                </td>
              </tr>
            ))}
            {result && result.data.length === 0 && (
              <tr>
                <td colSpan={6} className="px-4 py-6 text-center text-muted">
                  No users yet.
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

      {passwordFor && (
        <SetPasswordDialog
          user={passwordFor}
          onClose={() => setPasswordFor(null)}
          onDone={(message) => {
            setPasswordFor(null);
            setNotice(message);
          }}
        />
      )}
    </div>
  );
}
