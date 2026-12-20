"use client";

import { useEffect, useState, type FormEvent } from "react";
import { Banner, Button, Field, Input } from "@/components/ui";
import { ApiError, api } from "@/lib/api";
import type { User } from "@/lib/types";

const SETS = ["ABCDEFGHJKLMNPQRSTUVWXYZ", "abcdefghijkmnopqrstuvwxyz", "23456789", "!@#$%^&*-_=+?"];

/** A strong random password (16 chars, at least one of each class), from crypto.getRandomValues. */
export function generatePassword(length = 16): string {
  const all = SETS.join("");
  const rand = (n: number) => {
    // Rejection sampling avoids modulo bias.
    const limit = Math.floor(0x100000000 / n) * n;
    const buf = new Uint32Array(1);
    do crypto.getRandomValues(buf);
    while (buf[0] >= limit);
    return buf[0] % n;
  };
  const chars = SETS.map((s) => s[rand(s.length)]);
  while (chars.length < length) chars.push(all[rand(all.length)]);
  for (let i = chars.length - 1; i > 0; i--) {
    const j = rand(i + 1);
    [chars[i], chars[j]] = [chars[j], chars[i]];
  }
  return chars.join("");
}

/** Super admin: set another user's password (PUT /admin/users/{id}/password). */
export function SetPasswordDialog({
  user,
  onClose,
  onDone,
}: {
  user: User;
  onClose: () => void;
  onDone: (message: string) => void;
}) {
  const [password, setPassword] = useState("");
  const [confirmation, setConfirmation] = useState("");
  const [show, setShow] = useState(false);
  const [generated, setGenerated] = useState<string | null>(null);
  const [copied, setCopied] = useState(false);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<ApiError | null>(null);

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => e.key === "Escape" && !saving && onClose();
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [onClose, saving]);

  function generate() {
    const pw = generatePassword();
    setPassword(pw);
    setConfirmation(pw);
    setGenerated(pw);
    setError(null);
    setCopied(false);
    setShow(true);
  }

  async function copy() {
    if (!generated) return;
    try {
      await navigator.clipboard.writeText(generated);
      setCopied(true);
    } catch {
      setCopied(false);
    }
  }

  async function submit(e: FormEvent) {
    e.preventDefault();
    setSaving(true);
    setError(null);
    try {
      const res = await api.put<{ message: string }>(`/admin/users/${user.id}/password`, {
        password,
        password_confirmation: confirmation,
      });
      onDone(res.message);
    } catch (err) {
      setError(err instanceof ApiError ? err : new ApiError(0, "Something went wrong."));
    } finally {
      setSaving(false);
    }
  }

  const fieldErr = (f: string) => error?.fieldError(f);
  const generalError = error && !Object.keys(error.errors).length ? error.message : null;

  return (
    <div
      className="fixed inset-0 z-50 flex items-center justify-center bg-background/80 p-4 backdrop-blur-sm"
      onMouseDown={(e) => e.target === e.currentTarget && !saving && onClose()}
    >
      <div
        role="dialog"
        aria-modal="true"
        aria-labelledby="set-password-title"
        className="w-full max-w-md rounded-2xl border border-border bg-surface p-6 shadow-xl"
      >
        <h2 id="set-password-title" className="text-lg font-semibold text-foreground">
          Set password
        </h2>
        <p className="mt-1 text-sm text-muted">
          For <span className="text-foreground">{user.email}</span>. They will be signed out everywhere.
        </p>

        <form onSubmit={submit} className="mt-5 space-y-4">
          {generalError && <Banner>{generalError}</Banner>}

          <Field label="New password" htmlFor="new-password" error={fieldErr("password")}>
            <div className="flex gap-2">
              <Input
                id="new-password"
                type={show ? "text" : "password"}
                autoComplete="new-password"
                value={password}
                onChange={(e) => {
                  setPassword(e.target.value);
                  setGenerated(null);
                  setError(null);
                }}
                required
                minLength={8}
                autoFocus
              />
              <Button type="button" variant="secondary" onClick={() => setShow((s) => !s)} aria-pressed={show}>
                {show ? "Hide" : "Show"}
              </Button>
            </div>
          </Field>

          <Field label="Confirm password" htmlFor="confirm-password" error={fieldErr("password_confirmation")}>
            <Input
              id="confirm-password"
              type={show ? "text" : "password"}
              autoComplete="new-password"
              value={confirmation}
              onChange={(e) => {
                setConfirmation(e.target.value);
                setGenerated(null);
              }}
              required
            />
          </Field>

          <div>
            <Button type="button" variant="secondary" onClick={generate}>
              Generate
            </Button>
          </div>

          {generated && (
            <div className="rounded-lg border border-border bg-surface-hover p-3">
              <div className="flex items-center gap-2">
                <code className="min-w-0 flex-1 break-all font-mono text-sm text-foreground" data-testid="generated-password">
                  {generated}
                </code>
                <Button type="button" variant="secondary" onClick={copy}>
                  {copied ? "Copied" : "Copy"}
                </Button>
              </div>
              <p className="mt-2 text-xs text-muted">Shown once — copy it now.</p>
            </div>
          )}

          <div className="flex justify-end gap-2 pt-2">
            <Button type="button" variant="ghost" onClick={onClose} disabled={saving}>
              Cancel
            </Button>
            <Button type="submit" loading={saving}>
              Set password
            </Button>
          </div>
        </form>
      </div>
    </div>
  );
}
