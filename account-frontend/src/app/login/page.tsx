"use client";

import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import { Suspense, useState, type FormEvent } from "react";
import { AuthShell } from "@/components/AuthShell";
import { RequireGuest } from "@/components/RouteGuard";
import { Banner, Button, Field, Input } from "@/components/ui";
import { api, ApiError, sessionEndMessage } from "@/lib/api";
import { useAuth } from "@/lib/auth-context";
import { homeRouteFor } from "@/lib/routing";
import { isAllowedProductUrl, isSafeRelativePath, type RedirectOrigins } from "@/lib/safe-redirect";
import type { User } from "@/lib/types";

function LoginForm() {
  const router = useRouter();
  const params = useSearchParams();
  const { refresh } = useAuth();

  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  // Set when the server signed this browser out (e.g. the account signed in on another device).
  const endedMessage = sessionEndMessage(params.get("reason"));

  async function onSubmit(e: FormEvent) {
    e.preventDefault();
    setError(null);
    setSubmitting(true);

    try {
      await api.post<{ user: User }>("/auth/login", { email, password });
      const user = await refresh();
      // ?next= is only followed to this site or our products (lib/safe-redirect.ts).
      const next = params.get("next");
      if (next && isSafeRelativePath(next)) {
        router.replace(next);
      } else if (next && /^https?:\/\//i.test(next)) {
        const allowed = await api.get<RedirectOrigins>("/auth/redirect-origins", { skipAuthRedirect: true }).catch(() => null);
        if (allowed && isAllowedProductUrl(next, allowed)) window.location.href = next;
        else router.replace(homeRouteFor(user));
      } else {
        router.replace(homeRouteFor(user));
      }
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Something went wrong. Please try again.");
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <AuthShell title="Sign in to RE-Account" subtitle="Access every RE product with one account.">
      <form className="space-y-4" onSubmit={onSubmit}>
        {endedMessage && !error && <Banner variant="info">{endedMessage}</Banner>}
        {error && <Banner>{error}</Banner>}

        <Field label="Email" htmlFor="email">
          <Input
            id="email"
            type="email"
            autoComplete="email"
            required
            value={email}
            onChange={(e) => setEmail(e.target.value)}
          />
        </Field>

        <Field label="Password" htmlFor="password">
          <Input
            id="password"
            type="password"
            autoComplete="current-password"
            required
            value={password}
            onChange={(e) => setPassword(e.target.value)}
          />
        </Field>

        <div className="flex items-center justify-between text-sm">
          <Link href="/forgot-password" className="text-muted hover:text-foreground">
            Forgot password?
          </Link>
        </div>

        <Button type="submit" className="w-full" loading={submitting}>
          Sign in
        </Button>
      </form>

      <p className="mt-6 text-center text-sm text-muted">
        Don&apos;t have an account?{" "}
        <Link href="/register" className="text-foreground hover:underline">
          Create one
        </Link>
      </p>
    </AuthShell>
  );
}

export default function LoginPage() {
  return (
    <RequireGuest>
      <Suspense fallback={null}>
        <LoginForm />
      </Suspense>
    </RequireGuest>
  );
}
