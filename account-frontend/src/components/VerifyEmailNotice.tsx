"use client";

import { useState } from "react";
import { Banner, Button } from "@/components/ui";
import { api, ApiError } from "@/lib/api";

/**
 * "Verify your email" step (403 email_unverified): opening a product and accepting an invite need
 * a verified address (Admin → Security). Resend posts /auth/resend-verification (rate-limited);
 * "I've verified it" re-runs the blocked step.
 */
export function VerifyEmailNotice({ email, onContinue, continuing = false }: { email: string; onContinue: () => void; continuing?: boolean }) {
  const [sending, setSending] = useState(false);
  const [sent, setSent] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function resend() {
    setSending(true);
    setError(null);
    try {
      await api.post("/auth/resend-verification");
      setSent(true);
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Could not send the email. Please try again.");
    } finally {
      setSending(false);
    }
  }

  return (
    <div className="space-y-4">
      <p className="text-sm text-foreground">
        We sent a verification link to <span className="font-semibold">{email}</span>. Open it, then continue here.
      </p>
      {sent && <Banner variant="success">Sent. Check your inbox (and spam folder).</Banner>}
      {error && <Banner>{error}</Banner>}
      <Button className="w-full" loading={continuing} onClick={onContinue}>
        I&apos;ve verified it, continue
      </Button>
      <Button className="w-full" variant="secondary" loading={sending} onClick={resend}>
        Resend email
      </Button>
    </div>
  );
}
