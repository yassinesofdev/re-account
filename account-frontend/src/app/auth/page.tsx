"use client";

// Product sign-in (sign-in redesign 2026-11-29): one account; Personal and each org are *places*
// you open a product in.
//   1. Signed out: the same email + password page from every address (no org wording).
//   2. Signed in: the place picker — Personal + every org of the user. The org whose address the
//      sign-in came from is pre-selected (else Personal); orgs without a seat for this product
//      are shown disabled with the reason. RE-Account sends the token to the chosen place's own
//      address (Personal → app., an org → <slug>.), where the product checks it belongs there.
//   - `?place=personal|<org id>` (the product's "Switch to…" menu) continues straight to that
//     place when it's available. One available place only (e.g. no orgs) also continues directly.
//   - Super-admin-only products (re-data) have no places: Continue, or "restricted".

import { useSearchParams } from "next/navigation";
import { Suspense, useCallback, useEffect, useRef, useState, type FormEvent } from "react";
import { AuthShell } from "@/components/AuthShell";
import { Banner, Button, Field, Input } from "@/components/ui";
import { VerifyEmailNotice } from "@/components/VerifyEmailNotice";
import { api, ApiError } from "@/lib/api";
import { useAuth } from "@/lib/auth-context";
import { setActiveContext } from "@/lib/context-storage";
import { orgHost } from "@/lib/tenant";

/** super_admin_only: only RE-Account super admins may sign in (e.g. re-data). */
type ProductInfo = { name: string; slug: string; super_admin_only?: boolean };
type HandoffInfo = { handoff_session: string; product: ProductInfo };

type Place = {
  type: "personal" | "org";
  id: string | null;
  name: string;
  slug: string | null;
  logo_url: string | null;
  brand_color: string | null;
  available: boolean;
  reason: "no_product_access" | "org_suspended" | "not_super_admin" | "no_personal_plan" | null;
};
type PlacesInfo = {
  places: Place[];
  selected: string | null;
  came_from: { id: string; name: string; slug: string; member: boolean } | null;
};

const PERSONAL = "personal";
const keyOf = (p: Place) => p.id ?? PERSONAL;

function reasonText(place: Place, productName: string): string | null {
  if (place.reason === "no_product_access") return `No ${productName} seat. Ask your admin.`;
  if (place.reason === "org_suspended") return "Suspended. Contact support.";
  if (place.reason === "no_personal_plan") return `No ${productName} plan on your personal account.`;
  return null;
}

/** Logo, or the initial on the org's brand colour (Personal: the user's initial on ink). */
function PlaceMark({ place, fallback }: { place: Place; fallback: string }) {
  if (place.logo_url) {
    // eslint-disable-next-line @next/next/no-img-element
    return <img src={place.logo_url} alt="" className="h-9 w-9 shrink-0 rounded-lg object-cover" />;
  }
  const letter = (place.type === "personal" ? fallback : place.name).trim().charAt(0).toUpperCase() || "?";
  return (
    <span
      aria-hidden
      className={`flex h-9 w-9 shrink-0 items-center justify-center rounded-lg text-sm font-semibold ${place.type === "personal" ? "bg-foreground text-background" : "border border-border bg-surface-hover text-foreground"}`}
      style={place.type === "org" && place.brand_color ? { backgroundColor: place.brand_color } : undefined}
    >
      {letter}
    </span>
  );
}

function AuthHandoffContent() {
  const params = useSearchParams();
  const product = params.get("product") ?? "";
  const redirect = params.get("redirect") ?? "";
  const wantedPlace = params.get("place");
  const { user, loading: authLoading, refresh } = useAuth();

  const [handoff, setHandoff] = useState<HandoffInfo | null>(null);
  const [handoffError, setHandoffError] = useState<string | null>(null);
  const [mode, setMode] = useState<"login" | "register">("login");
  const [name, setName] = useState("");
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [passwordConfirmation, setPasswordConfirmation] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [switchingAccount, setSwitchingAccount] = useState(false);
  const [notSuperAdmin, setNotSuperAdmin] = useState(false);
  const [places, setPlaces] = useState<PlacesInfo | null>(null);
  // 403 email_unverified: opening a product needs a verified email (Admin → Security).
  const [unverifiedEmail, setUnverifiedEmail] = useState<string | null>(null);
  const [placesNonce, setPlacesNonce] = useState(0);
  const [choice, setChoice] = useState<string>(PERSONAL);
  const autoTried = useRef(false);

  useEffect(() => {
    if (!product || !redirect) {
      setHandoffError("This link is missing required product information.");
      return;
    }
    api
      .get<HandoffInfo>(`/auth/handoff?${new URLSearchParams({ product, redirect }).toString()}`, { skipAuthRedirect: true })
      .then(setHandoff)
      .catch((err) => setHandoffError(err instanceof ApiError ? err.message : "Unable to start sign-in."));
  }, [product, redirect]);

  /** Sends the token to the chosen place's address (RE-Account builds it). */
  const complete = useCallback(
    async (place: Place | null) => {
      if (!handoff) return;
      setSubmitting(true);
      setError(null);
      try {
        const { redirect_url } = await api.post<{ redirect_url: string }>("/auth/handoff/complete", {
          handoff_session: handoff.handoff_session,
          org_id: place?.type === "org" ? place.id : undefined,
        });
        if (place) {
          setActiveContext(place.type === "org" && place.id && place.slug
            ? { type: "org", orgId: place.id, slug: place.slug, name: place.name }
            : { type: "personal" });
        }
        window.location.href = redirect_url;
      } catch (err) {
        if (err instanceof ApiError && err.code === "not_super_admin") setNotSuperAdmin(true);
        else if (err instanceof ApiError && err.code === "email_unverified") setUnverifiedEmail(String(err.data.email ?? ""));
        else setError(err instanceof ApiError ? err.message : "Something went wrong. Please try again.");
        setSubmitting(false);
      }
    },
    [handoff],
  );

  // Signed in: load the places, then continue straight away when there's nothing to choose.
  useEffect(() => {
    if (!handoff || !user) return;
    if (handoff.product.super_admin_only) {
      if (!autoTried.current) {
        autoTried.current = true;
        complete(null);
      }
      return;
    }
    api
      .get<PlacesInfo>(`/auth/handoff/places?${new URLSearchParams({ handoff_session: handoff.handoff_session }).toString()}`)
      .then((info) => {
        setUnverifiedEmail(null);
        setPlaces(info);
        const available = info.places.filter((p) => p.available);
        const wanted = wantedPlace ? info.places.find((p) => keyOf(p) === wantedPlace && p.available) : undefined;
        // Pre-select: the requested place, else the address it came from, else Personal — whichever
        // can open the product (e.g. Personal can't for Studio without a personal plan).
        const preferred = [wanted, info.places.find((p) => p.id === info.selected), info.places.find((p) => p.type === "personal")]
          .find((p) => p?.available) ?? available[0];
        setChoice(preferred ? keyOf(preferred) : PERSONAL);
        if (autoTried.current) return;
        autoTried.current = true;
        if (wanted) complete(wanted);
        // Only one place, or only one that can open it besides a plan-less Personal (Studio): go
        // straight there. Orgs without a seat keep the picker so their reason stays visible.
        else if (!wantedPlace && available.length === 1
          && info.places.every((p) => p.available || p.reason === "no_personal_plan")) complete(available[0]);
      })
      .catch((err) => {
        if (err instanceof ApiError && err.code === "email_unverified") setUnverifiedEmail(String(err.data.email ?? ""));
        else setError(err instanceof ApiError ? err.message : "Could not load your places.");
      });
  }, [handoff, user, wantedPlace, complete, placesNonce]);

  async function switchAccount() {
    setSwitchingAccount(true);
    setError(null);
    try {
      await api.post("/auth/logout");
      setNotSuperAdmin(false);
      setPlaces(null);
      autoTried.current = false;
      await refresh();
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Could not sign out. Please try again.");
    } finally {
      setSwitchingAccount(false);
    }
  }

  async function onSubmit(e: FormEvent) {
    e.preventDefault();
    if (!handoff) return;
    setError(null);
    setSubmitting(true);
    try {
      if (mode === "register") {
        // A new account has no orgs yet: straight to Personal.
        const { redirect_url } = await api.post<{ redirect_url: string }>("/auth/register", {
          name, email, password, password_confirmation: passwordConfirmation, handoff_session: handoff.handoff_session,
        });
        setActiveContext({ type: "personal" });
        window.location.href = redirect_url;
        return;
      }
      // Sign in only; the place picker follows (effect above).
      await api.post("/auth/login", { email, password });
      await refresh();
      setSubmitting(false);
    } catch (err) {
      if (err instanceof ApiError && err.code === "not_super_admin") setNotSuperAdmin(true);
      else if (err instanceof ApiError && err.code === "email_unverified") {
        // Registered and signed in; the address needs verifying first.
        setUnverifiedEmail(String(err.data.email ?? ""));
        await refresh();
      } else setError(err instanceof ApiError ? err.message : "Something went wrong. Please try again.");
      setSubmitting(false);
    }
  }

  if (handoffError) {
    return (
      <AuthShell title="Sign-in link invalid">
        <Banner>{handoffError}</Banner>
      </AuthShell>
    );
  }

  if (!handoff || authLoading) {
    return (
      <AuthShell title="Loading…">
        <p className="text-center text-sm text-muted">Preparing sign-in…</p>
      </AuthShell>
    );
  }

  const productName = handoff.product.name;
  const otherAccount = (
    <button
      type="button"
      onClick={switchAccount}
      disabled={switchingAccount}
      className="w-full text-center text-xs text-muted hover:text-foreground disabled:opacity-50"
    >
      {switchingAccount ? "Signing out…" : "Use a different account"}
    </button>
  );

  if (user && unverifiedEmail !== null) {
    return (
      <AuthShell title="Verify your email" subtitle={`to continue to ${productName}`}>
        <div className="space-y-4">
          <VerifyEmailNotice
            email={unverifiedEmail || user.email}
            onContinue={() => {
              autoTried.current = false;
              setPlacesNonce((n) => n + 1);
            }}
          />
          {otherAccount}
        </div>
      </AuthShell>
    );
  }

  if (notSuperAdmin) {
    return (
      <AuthShell title={`${productName} is restricted`} subtitle={user ? `Signed in as ${user.email}` : undefined}>
        <div className="space-y-4">
          <Banner variant="info">
            <span className="font-semibold">{productName}</span> is only available to RE-Account super admins. Your
            account doesn&apos;t have super admin access.
          </Banner>
          {user && otherAccount}
        </div>
      </AuthShell>
    );
  }

  if (user) {
    const list = places?.places ?? [];
    const chosen = list.find((p) => keyOf(p) === choice);
    const cameFrom = places?.came_from;
    const cameFromPlace = cameFrom ? list.find((p) => p.id === cameFrom.id) : undefined;

    return (
      <AuthShell title={`Open ${productName}`} subtitle={`Signed in as ${user.email}`}>
        <div className="space-y-4">
          {error && <Banner>{error}</Banner>}
          {cameFrom && !cameFrom.member && (
            <Banner variant="info">
              You&apos;re not a member of <span className="font-semibold">{cameFrom.name}</span>. Choose where to go.
            </Banner>
          )}
          {/* "Open in <org>" from RE-Account (?place=) for a place that can't open it now. */}
          {wantedPlace && places && (() => {
            const w = list.find((p) => keyOf(p) === wantedPlace);
            if (w?.available) return null;
            return (
              <Banner variant="info">
                {w ? (
                  <>
                    You can&apos;t open {productName} in <span className="font-semibold">{w.name}</span>
                    {reasonText(w, productName) ? `: ${reasonText(w, productName)}` : "."} Choose where to go.
                  </>
                ) : (
                  <>That place isn&apos;t available for your account. Choose where to go.</>
                )}
              </Banner>
            );
          })()}
          {cameFromPlace && !cameFromPlace.available && (
            <Banner variant="info">
              You can&apos;t open {productName} in <span className="font-semibold">{cameFromPlace.name}</span>. Choose where
              to go.
            </Banner>
          )}

          {!places ? (
            <div className="space-y-2" aria-hidden>
              {[0, 1].map((i) => (
                <div key={i} className="h-[58px] animate-pulse rounded-xl bg-surface-hover" />
              ))}
            </div>
          ) : (
            <fieldset>
              <legend className="mb-2 text-sm font-medium text-foreground">Where do you want to go?</legend>
              <div className="space-y-2" role="radiogroup">
                {list.map((place) => {
                  const key = keyOf(place);
                  const selected = key === choice;
                  const reason = reasonText(place, productName);
                  return (
                    <label
                      key={key}
                      className={`flex items-center gap-3 rounded-xl border px-3 py-2.5 transition-colors duration-200 ${
                        !place.available
                          ? "cursor-not-allowed border-border opacity-60"
                          : selected
                            ? "cursor-pointer border-foreground ring-1 ring-foreground"
                            : "cursor-pointer border-border hover:bg-surface-hover"
                      }`}
                    >
                      <input
                        type="radio"
                        name="place"
                        value={key}
                        className="sr-only"
                        checked={selected}
                        disabled={!place.available}
                        onChange={() => setChoice(key)}
                      />
                      <PlaceMark place={place} fallback={user.name || user.email} />
                      <span className="min-w-0 flex-1">
                        <span className="block truncate text-sm font-semibold text-foreground">{place.name}</span>
                        <span className="block truncate text-xs text-muted">
                          {reason ?? (place.type === "org" && place.slug ? orgHost(place.slug) : "Just you")}
                        </span>
                      </span>
                      {selected && place.available && (
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="shrink-0 text-foreground" aria-hidden>
                          <path d="M5 12l5 5L20 7" strokeLinecap="round" strokeLinejoin="round" />
                        </svg>
                      )}
                    </label>
                  );
                })}
              </div>
            </fieldset>
          )}

          <Button className="w-full" loading={submitting} disabled={!chosen?.available} onClick={() => chosen && complete(chosen)}>
            Continue{chosen ? ` to ${chosen.name}` : ""}
          </Button>
          {otherAccount}
        </div>
      </AuthShell>
    );
  }

  const superAdminOnly = Boolean(handoff.product.super_admin_only);

  return (
    <AuthShell title="Sign in to RE-Account" subtitle={`to continue to ${productName}`}>
      {superAdminOnly ? (
        <p className="mb-4 text-center text-xs text-muted">Super admins only.</p>
      ) : (
        <div className="mb-4 flex rounded-lg border border-border p-1 text-sm">
          <button
            className={`flex-1 rounded-md py-1.5 ${mode === "login" ? "bg-surface-hover text-foreground" : "text-muted"}`}
            onClick={() => setMode("login")}
            type="button"
          >
            Sign in
          </button>
          <button
            className={`flex-1 rounded-md py-1.5 ${mode === "register" ? "bg-surface-hover text-foreground" : "text-muted"}`}
            onClick={() => setMode("register")}
            type="button"
          >
            Register
          </button>
        </div>
      )}

      <form className="space-y-4" onSubmit={onSubmit}>
        {error && <Banner>{error}</Banner>}

        {mode === "register" && (
          <Field label="Full name" htmlFor="name">
            <Input id="name" required value={name} onChange={(e) => setName(e.target.value)} />
          </Field>
        )}

        <Field label="Email" htmlFor="email">
          <Input id="email" type="email" autoComplete="email" required value={email} onChange={(e) => setEmail(e.target.value)} />
        </Field>

        <Field label="Password" htmlFor="password">
          <Input
            id="password"
            type="password"
            autoComplete={mode === "login" ? "current-password" : "new-password"}
            required
            minLength={mode === "register" ? 8 : undefined}
            value={password}
            onChange={(e) => setPassword(e.target.value)}
          />
        </Field>

        {mode === "register" && (
          <Field label="Confirm password" htmlFor="password_confirmation">
            <Input
              id="password_confirmation"
              type="password"
              autoComplete="new-password"
              required
              minLength={8}
              value={passwordConfirmation}
              onChange={(e) => setPasswordConfirmation(e.target.value)}
            />
          </Field>
        )}

        <Button type="submit" className="w-full" loading={submitting}>
          {mode === "login" ? "Sign in" : "Create account"}
        </Button>
      </form>
    </AuthShell>
  );
}

export default function AuthHandoffPage() {
  return (
    <Suspense fallback={null}>
      <AuthHandoffContent />
    </Suspense>
  );
}
