"use client";

import { useState } from "react";
import { ApiError } from "@/lib/api";

/**
 * "Have a code?" field. `onApply(code)` checks it (throws ApiError with a `coupon_code` field
 * error when refused); `applied` shows the accepted code with a Remove link.
 */
export function CouponField({
  applied,
  description,
  onApply,
  onRemove,
}: {
  applied: string | null;
  description?: string | null;
  onApply: (code: string) => Promise<void>;
  onRemove: () => void;
}) {
  const [open, setOpen] = useState(false);
  const [code, setCode] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  if (applied) {
    return (
      <div className="flex flex-wrap items-center gap-2 text-sm">
        <span className="rounded-full border border-border px-2.5 py-0.5 font-medium text-foreground">{applied}</span>
        {description && <span className="text-muted">{description}</span>}
        <button type="button" onClick={onRemove} className="text-muted underline-offset-2 hover:text-foreground hover:underline">
          Remove
        </button>
      </div>
    );
  }

  if (!open) {
    return (
      <button type="button" onClick={() => setOpen(true)} className="text-sm text-muted underline-offset-2 hover:text-foreground hover:underline">
        Have a code?
      </button>
    );
  }

  async function apply() {
    const value = code.trim();
    if (!value) return;
    setBusy(true);
    setError(null);
    try {
      await onApply(value);
      setCode("");
      setOpen(false);
    } catch (e) {
      setError(e instanceof ApiError ? e.fieldError("coupon_code") ?? e.message : "Couldn't check the code.");
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="space-y-1">
      <div className="flex gap-2">
        <input
          aria-label="Discount code"
          placeholder="Discount code"
          value={code}
          autoFocus
          onChange={(e) => setCode(e.target.value.toUpperCase())}
          onKeyDown={(e) => {
            if (e.key === "Enter") {
              e.preventDefault();
              apply();
            }
          }}
          className="w-44 rounded-lg border border-border bg-surface px-3 py-1.5 text-sm uppercase text-foreground focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent"
        />
        <button
          type="button"
          disabled={busy || !code.trim()}
          onClick={apply}
          className="rounded-lg border border-border bg-surface px-3 py-1.5 text-sm font-medium text-foreground transition-colors hover:bg-surface-hover disabled:opacity-50"
        >
          {busy ? "…" : "Apply"}
        </button>
      </div>
      {error && <p className="text-xs text-danger">{error}</p>}
    </div>
  );
}
