"use client";

import { useEffect, useState, type FormEvent } from "react";
import { Banner, Button, Card, Field, Input } from "@/components/ui";
import { ApiError, api } from "@/lib/api";

type SecuritySettings = {
  max_sessions_per_user: number;
  session_check_seconds: number;
  session_fail_open_minutes: number;
  account_session_days: number;
  product_session_days: number;
  require_verified_email: boolean;
};
type NumberKey = Exclude<keyof SecuritySettings, "require_verified_email">;

type SecurityResponse = { settings: SecuritySettings; defaults: SecuritySettings };

/** The form keeps numbers as typed. */
type SecurityForm = Record<NumberKey, string> & { require_verified_email: boolean };
const toForm = (s: SecuritySettings): SecurityForm => ({
  max_sessions_per_user: String(s.max_sessions_per_user),
  session_check_seconds: String(s.session_check_seconds),
  session_fail_open_minutes: String(s.session_fail_open_minutes),
  account_session_days: String(s.account_session_days),
  product_session_days: String(s.product_session_days),
  require_verified_email: s.require_verified_email,
});

const FIELDS: { key: NumberKey; label: string; help: string; min: number; max: number }[] = [
  {
    key: "account_session_days",
    label: "RE-Account session length (days)",
    help: "How long people stay signed in to RE-Account without using it. Each use restarts the count. Keep it the same as the product session length.",
    min: 1,
    max: 90,
  },
  {
    key: "product_session_days",
    label: "Product session length (days)",
    help: "How long Intelligence, Studio and Data Admin keep people signed in without use. Each use restarts the count. Keep it the same as the RE-Account session length.",
    min: 1,
    max: 90,
  },
  {
    key: "max_sessions_per_user",
    label: "Max active sessions per user",
    help: "Signing in on another device signs out the oldest one. 1 = only the latest device stays signed in.",
    min: 1,
    max: 100,
  },
  {
    key: "session_check_seconds",
    label: "Products re-check every (seconds)",
    help: "How quickly Intelligence and Data Admin notice a sign-out. Lower is faster but makes more calls.",
    min: 5,
    max: 3600,
  },
  {
    key: "session_fail_open_minutes",
    label: "Keep working while RE-Account is down (minutes)",
    help: "If products can't reach RE-Account, signed-in users keep working this long, then are signed out. 0 = sign out at once.",
    min: 0,
    max: 1440,
  },
];

/** Super admin → Security: sign-in session limits (account-backend `admin/security`). */
export default function AdminSecurityPage() {
  const [data, setData] = useState<SecurityResponse | null>(null);
  const [form, setForm] = useState<SecurityForm | null>(null);
  const [error, setError] = useState<ApiError | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    api.get<SecurityResponse>("/admin/security").then((r) => {
      setData(r);
      setForm(toForm(r.settings));
    });
  }, []);

  async function save(e: FormEvent) {
    e.preventDefault();
    if (!form) return;
    setSaving(true);
    setError(null);
    setNotice(null);
    try {
      const r = await api.put<SecurityResponse>("/admin/security", {
        max_sessions_per_user: Number(form.max_sessions_per_user),
        session_check_seconds: Number(form.session_check_seconds),
        session_fail_open_minutes: Number(form.session_fail_open_minutes),
        account_session_days: Number(form.account_session_days),
        product_session_days: Number(form.product_session_days),
        require_verified_email: form.require_verified_email,
      });
      setData(r);
      setForm(toForm(r.settings));
      setNotice("Security settings saved. Products pick them up within a few minutes.");
    } catch (err) {
      setError(err instanceof ApiError ? err : new ApiError(0, "Could not save security settings."));
    } finally {
      setSaving(false);
    }
  }

  if (!form || !data) return <p className="text-sm text-muted">Loading…</p>;

  return (
    <div className="max-w-2xl">
      <h1 className="text-xl font-semibold text-foreground">Security</h1>
      <p className="mt-1 text-sm text-muted">
        Sign-in sessions for RE-Account and every product. Super admins follow the same rules.
      </p>

      <Card className="mt-6">
        <form className="space-y-4" onSubmit={save}>
          {notice && <Banner variant="success">{notice}</Banner>}
          {error && !Object.keys(error.errors).length && <Banner>{error.message}</Banner>}

          {FIELDS.map((f) => (
            <Field key={f.key} label={f.label} htmlFor={f.key} error={error?.fieldError(f.key)}>
              <Input
                id={f.key}
                type="number"
                min={f.min}
                max={f.max}
                step={1}
                required
                className="sm:max-w-40 tabular-nums"
                value={form[f.key]}
                onChange={(e) => setForm({ ...form, [f.key]: e.target.value })}
              />
              <p className="mt-1.5 text-xs text-muted">
                {f.help} Default: {data.defaults[f.key]}.
              </p>
            </Field>
          ))}

          {form.account_session_days !== form.product_session_days && (
            <Banner variant="info">
              The two session lengths differ: people will be signed out of one before the other.
            </Banner>
          )}

          <div>
            <label className="flex items-center gap-3 text-sm font-medium text-foreground">
              <input
                type="checkbox"
                checked={form.require_verified_email}
                onChange={(e) => setForm({ ...form, require_verified_email: e.target.checked })}
                className="h-4 w-4 accent-[var(--color-accent)]"
              />
              Require a verified email
            </label>
            <p className="mt-1.5 text-xs text-muted">
              People confirm their email before opening a product or joining an organization. Super admins are exempt.
              Default: {data.defaults.require_verified_email ? "on" : "off"}.
            </p>
          </div>

          <Button type="submit" loading={saving}>
            Save
          </Button>
        </form>
      </Card>
    </div>
  );
}
