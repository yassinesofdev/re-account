# account-frontend — RE-Account web UI

Sign-up, login, profile, orgs/members, plans, super-admin pages, and the **product handoff** page that products (e.g. `re`) send users to for sign-in. Talks only to `account-backend`. See `../README.md` for the whole RE-Account service.

- **Stack:** Next.js 15.5 (App Router), React 19.0, TypeScript strict, Tailwind v4 (`@tailwindcss/postcss`). No data/state/form libs, no tests.
- **Port:** 3742 · API: `NEXT_PUBLIC_API_URL` (default `http://account-api.re.localsite:8338/api`) · Org address domain: `NEXT_PUBLIC_TENANT_DOMAIN` (default `re.localsite`; prod `re-es.xyz`, GitHub variable + Docker build arg; compose sets it for dev)
- **Run:** `docker compose up account-frontend` from `infra/local/` (or `npm run dev -- --port 3742`). Prod image: `Dockerfile` target `prod` (standalone).
- Path alias `@/*` → `./src/*`.

## Layout
- `src/app/` — routes:
  - auth: `/login`, `/register`, `/forgot-password`, `/reset-password`, `/verify-email`
  - handoff: `/auth?product=&redirect=`
  - user: `/dashboard` (personal home: Personal card, **Products store** `components/ProductStore.tsx` from `GET /store`: no plan → "Buy as solo" (personal PlanPicker → Checkout), plan → "Open" (`app_url`) + "Upgrade"; a retired free plan reads "Free (retired)"; a product held through an org → "Through <org>" + "Open in <org>" (org host), Buy as solo kept only where sold; then Organizations: each card lists the user's products there with Open; data from `useStore()`). Org overview `/orgs/[slug]` has "Your products here" (`my_products`, Open in <org>). The TopNav Personal/org switcher follows the URL (`/orgs/{slug}…` → that org, else Personal), not localStorage (2026-12-04), `/profile`, `/invites/[token]`, `/billing/return?session_id=` (Stripe Checkout success URL)
  - orgs: `/orgs/new`, `/orgs/[slug]` (+ `/settings`, `/members`)
  - super admin: `/admin`, `/admin/users` (per-row **Set password**, hidden on your own row → `SetPasswordDialog`: new + confirm, Show/Hide, **Generate** = 16-char `crypto.getRandomValues` password with Copy + "Shown once — copy it now"; `PUT /admin/users/{id}/password`, 422 field errors inline, success banner "Password updated; <email> was signed out everywhere."), `/admin/orgs`, `/admin/products`, `/admin/products/[id]/plans`
- `src/components/` — `ui.tsx` primitives (Button, LinkButton, Input, Label, Field, Card, Banner); `AuthShell`, `RouteGuard` (RequireAuth / RequireGuest / RequireSuperAdmin), TopNav, AdminNav, OrgTabs, ProductSelector, PlanPicker, BillingStatus (+ `BillingErrorBanner`), SeatChangePanel, LeaveOrgButton, ThemeToggle, SetPasswordDialog (+ `generatePassword()`).
- `src/lib/`:
  - `api.ts` — fetch wrapper
  - `auth-context.tsx` — AuthProvider: `/auth/me` + `/orgs`
  - `types.ts`
  - `context-storage.ts` — Personal/Org context in localStorage `reaccount:context`
  - `billing.ts` — `changePlan(path, planId, {quantity, proration_date}?)`, `previewOrgChange`, `openPortal`, `formatPrice`/`formatSeatPrice`/`formatMoney`/`formatDate`, `useBillingFlag` (`?billing=success|canceled`)
  - `theme.ts` (`useThemePref`, `setThemePref`) + `theme-script.ts` (`THEME_KEY`, inline pre-paint script)
  - `useOrg.ts` (org + `myRole` + `permissions` from the backend policy), `useProducts.ts`, `routing.ts`
  - `tenant.ts` — `TENANT_DOMAIN`, `orgHost(slug)` (`acme.re-es.xyz`), `orgUrl(slug)` (https; http for localhost), `toSlugInput`/`slugify` (lowercase DNS label, max 63), `SlugAvailability` type

- **Super admins and the customer pages** (2026-12-03): they only reach `/profile` and `/billing/return` (others bounce to `/admin`). There `TopNav` shows an **Admin console** pill next to their name, the logo goes to `/admin` (`homeRouteFor`), and the Personal/org switcher is hidden (its pages bounce them). `/profile` says "Your personal account…" and, for super admins, a banner that plan/credits are theirs personally + "Back to the admin console". `AdminNav` has **My profile** (→ `/profile`).

## How it talks to the API (`src/lib/api.ts`)
- Sanctum SPA cookie auth: `credentials: "include"`, `Accept: application/json`.
- Before the first non-GET request it fetches `{root}/sanctum/csrf-cookie` once, then sends `X-XSRF-TOKEN` from the `XSRF-TOKEN` cookie.
- On a 401 it hard-redirects to `/login?next=…`; pass `skipAuthRedirect: true` to opt out.
- Errors throw `ApiError(status, message, errors, code?, data)`. `fieldError(field)` reads the first Laravel 422 field error. `code` is the machine-readable error: access `seat_limit_reached`, `no_product_access`, `not_super_admin`, or billing (`seats_over_limit`, `billing_period_mismatch`, `subscription_ending`, `seat_change_scheduled`, `plan_ending`, `billing_issue`, `payment_failed`, `plan_not_purchasable`, `no_billing_account`, `billing_unavailable`, `stripe_error`, `plan_has_paid_subscribers`); `data` is the full payload (e.g. `seats_used`).
- Use `api.get/post/put/delete<T>`. Don't call `fetch` directly.

## Handoff flow (`src/app/auth/page.tsx`): one sign-in, then places (2026-11-29)
One account; Personal and each org are *places* the user opens a product in.
1. `GET /auth/handoff?product=&redirect=` → `{handoff_session, product}` (its `tenant` field is no longer used here).
2. Signed out: the same page from every address — "Sign in to RE-Account · to continue to {product}", Sign in / Register tabs (Register hidden only for super-admin-only products), email + password. No org wording. Login posts `/auth/login` without the handoff, then the picker follows; Register posts with `handoff_session` and goes straight to Personal (a new account has no orgs).
3. Signed in: **place picker** "Open {product}" — `GET /auth/handoff/places?handoff_session=` → `{places, selected, came_from}`: Personal + every org (logo/initial, `orgHost(slug)`), the org whose address it came from pre-selected (else Personal); orgs without a seat (`no_product_access`) or suspended are listed disabled with the reason ("No {product} seat. Ask your admin."); a `came_from` org the user isn't in / can't open shows an info banner. Continue → `POST /auth/handoff/complete {handoff_session, org_id?}` (none = Personal); RE-Account returns the chosen place's own callback + token (Personal → app., org → `<slug>.`). "Use a different account" signs out of RE-Account.
4. Continues without the picker when `?place=personal|<org id>` names an available place (the products' **Switch to…** menu) or when Personal is the only place. Super-admin-only products (re-data): no picker, straight to `handoff/complete`; 403 `not_super_admin` shows "{product} is restricted".

- **Verify-email step** (`components/VerifyEmailNotice.tsx`): a 403 `email_unverified` from places/complete/register (here) or invite accept shows "Verify your email" with "I've verified it, continue" (re-runs the step) and "Resend email".
- **Login `?next=`** (`lib/safe-redirect.ts`): followed only when it's a relative path on this site (not `//` or `/\`) or an absolute URL on a product origin from `GET /auth/redirect-origins`; else the default home. Tests: `node --test tests/*.test.mjs` (Node strips TS).
- **Profile → Change email** (`ChangeEmailCard` in `src/app/profile/page.tsx`): new email + current password → `PUT /profile`; shows "Verification sent to <new>" and that the old address got a notice; current address with verified / not verified + "Resend link".
- 429 `too_many_attempts` messages come from the backend and show in the form banners as they are.

## Org product access (`/orgs/[slug]/members`)
- Seat pills per product from `GET /orgs/{slug}/seats` ("RE Intel 2/3"); one members table with a toggle column per org product (`PUT /orgs/{slug}/members/{userId}/products` with `{products: [{product_id}]}`). **No product roles here** (2026-11-29, `.project/plans/app-roles.md`): roles like Intelligence Manager/Agent are set inside the product (Intelligence → Settings → Roles). A full product disables off→on toggles and shows a note (owner: link to Settings to upgrade). Members see read-only ✓/—.
- Invite form: email, org role, product checkboxes (**none pre-selected**, full products disabled). Pending invites list their products; the invite accept page shows them too.
- `/admin/products`: the product form has an optional **Org address redirect URL** (`tenant_redirect_url`, `https://{tenant}.example.com/…`), and a "Super admins only" checkbox; the table's Access column shows the "Super admins only" badge. (The Roles editor was removed 2026-11-29: products own their roles.)

## Org address (slug = subdomain)
- `/orgs/new`: "Your address" input rendered as `[ acme ] .<TENANT_DOMAIN>`, auto-filled from the name until edited, sanitised as typed (`toSlugInput`; trailing hyphens trimmed for the check/submit), live full-URL preview, and a debounced (350 ms) `GET /orgs/slug-availability?slug=` note: available / taken / reserved / invalid, with a one-click "Use <suggestion>". Submit is disabled while unavailable; the backend still validates (422 on `slug`).
- Read-only: the org overview shows `orgHost(slug)`; Settings → Profile shows "Web address" (`orgUrl`). Slugs aren't editable in the UI.

## Org roles and settings
- **Gate UI on `permissions` from `useOrg`** (`update`, `manage_invites`, `manage_members`, `manage_product_access`, `manage_billing`, `delete`, `leave`), never on the role string. The backend (`OrganizationPolicy`) is the source of truth; the UI only hides what would 403.
- `/orgs/[slug]/members`: owner/admins get invite, role select (admin↔member, never on the owner row), remove (not owner, not self), product toggles. Ownership can never be transferred: there is no "Make owner" and no owner option in role selects. Members get a read-only table with a note. Admins/members see **Leave organization** (`LeaveOrgButton`: `POST /orgs/{slug}/leave`, clears the active context via `clearOrgContext`, goes to `/dashboard`).
- `/orgs/[slug]/settings`: one form, sections **Profile** (logo upload `POST /orgs/{slug}/logo`, name, website, contact email, phone, address, city) / **Dubai registration** (RERA ORN, trade licence) / **Defaults** (timezone, default Asia/Dubai; brand colour hex) → `PUT /orgs/{slug}`; members see it disabled with a banner. Then Plan & seats; then **Danger zone** (owner only: delete by typing the exact org name; the owner can't leave). Non-owners get a "Leave organization" card instead.

## Billing (Stripe, see `.project/plans/stripe.md` and, for orgs, `.project/plans/per-seat-billing.md`)
- Hosted Stripe Checkout + Customer Portal only: no card UI, no publishable key, no new env vars.
- `PUT /profile/subscription` or `/orgs/{slug}/subscription` `{plan_id}` is the single plan-change call; the backend answers `result: changed|scheduled|resumed|checkout`. `changePlan()` follows `checkout_url`; never re-implement billing rules in the UI.
- Checkout returns to `/billing/return?session_id=`, which polls `GET /billing/checkout-sessions/{id}` (2 s, 15 tries) and redirects to `/profile` or `/orgs/{slug}/settings` with `?billing=success|canceled`. Stripe's cancel URL lands there directly with `?billing=canceled`.
- **Org plans are per seat** (min seats per plan, quarterly/yearly). Settings → Plan & seats shows purchased / in use / billing date, "N seats from <date>" + "Keep N seats" for a scheduled reduction, and (owner) **Add seats** / **Reduce seats**. Picking a plan or changing seats opens `SeatChangePanel`: stepper with a live total, then `POST /orgs/{slug}/subscription/preview` (debounced) gives the action and the amount due now (Stripe proration for added seats / co-termed products); Confirm sends `{plan_id, quantity, proration_date}`. Labels come from `preview.action`; `billing_unavailable` renders as a calm info banner. Org plans use graduated **seat bands** (`lib/seatPricing.ts`, same maths as the backend): PlanPicker shows "From $X / year for N seats" (+ "See seat pricing" band table, `components/SeatBands.tsx`), SeatChangePanel the band total, next-seat cost and breakdown, BillingStatus "N seats · $total / period". Money goes through `formatMoney(cents, currency?)` (currency setting; `setBillingCurrency`), plan prices through `formatPlanPrice`, VAT via `vatSuffix` (" + VAT" / " incl. VAT"; previews show the VAT part). No "up to N seats": the seat stepper's max is `max_seats`: the global free cap for free org plans, null for paid) and gets `confirmChanges={false}` there (the panel replaces the confirm() dialogs).
- Portal: `openPortal("/profile/billing/portal" | "/orgs/{slug}/billing/portal")`; only shown when `billing_portal_available` (org: owner only).
- Coupons: `/admin/coupons` (list with Stripe sync badge + Sync, form with Applies to Subscriptions/Credit packs/Both, scope, product/plan/pack chips, max uses, expiry, require card for 100%). `CouponField` ("Have a code?") in the store plan picker, SeatChangePanel (via the preview) and TopUp. Admin Users/Orgs: Partner/Demo label select + filter, "Apply coupon" (`components/AdminAccountTools.tsx`).
- Admin detail pages (`.project/plans/admin-accounts.md`): `/admin/users/[id]`, `/admin/orgs/[id]` (linked from the lists; left section nav) built from `components/AdminDetail.tsx` (DetailLayout, Section, Facts, Pill, ConfirmAction = inline confirm + reason, SubscriptionSection = per product plan/status + Change plan / Cancel at period end / Cancel now + "Open in Stripe", InvoicesSection, HistorySection + AuditDiff) and `AdminCredits.tsx`. Detail JSON + suspend/sign-out/verification come from the auth work (`AccountAdminController`); billing from `GET|PUT|POST admin/{users|orgs}/{id}/billing|invoices|subscription|subscription/cancel`. `/admin/audit`: filters (action or `domain.` prefix, target, dates, one account via `?target_type=&target_id=`), click a row for the before → after diff.
- Admin → Tax (`/admin/tax`): VAT settings (`GET|PUT /admin/billing/tax`: enabled, rate, inclusive/exclusive, label, country, TRN) with an example and the synced Stripe tax rate / tax ID.
- Admin plans (`/admin/products/[id]/plans`): org plans have "Minimum seats" + a seat-band editor (From auto · To ("and up" on the last) · Flat · Per seat, Add/Remove band, inline `price_bands.N.*` errors, live total + breakdown for N seats and totals for 1–10) and Quarterly/Yearly (Monthly only for existing monthly plans); personal plans have one price. The table shows `formatPlanPrice` ("From $X / year") + the band count. Paid plans need a billing period; `stripe_price_id` is optional (blank → use Sync). The Stripe column shows the backend's `stripe_sync_status` (Synced / Out of sync / Not synced / —) with a per-plan Sync button, plus "Sync all with Stripe" and a status line from `stripe_sync_summary`. The products list shows a summary badge. Badges + error text live in `components/StripeSync.tsx` (`billing_unavailable` → "Stripe isn't configured: set STRIPE_SECRET").

## Conventions
- **Every component is a client component** (`"use client"`). No server components, actions, route handlers or middleware.
- Data: `useEffect` + `useState` + `api.*`. Wrap pages that use `useSearchParams` in `<Suspense>`.
- Guard pages by wrapping their content in a `RouteGuard` component.
- Styling: use the theme token classes from `globals.css` (`bg-surface`, `text-muted`, `border-border`, `bg-accent`…), never raw colors. Dark by default; accent is indigo. Layouts use `max-w-5xl`. Reuse the `ui.tsx` primitives.
- Theme: Light / Dark / System (default). `ThemeToggle` (cycling icon button in TopNav, AdminNav and AuthShell) stores the choice in localStorage `reaccount:theme` and sets `<html data-theme="light|dark">`; System removes the attribute and `globals.css` follows `prefers-color-scheme` via `:root:not([data-theme])`. The root layout's `<head>` inline script applies the stored value before paint (`<html suppressHydrationWarning>`). New tokens need values in all three blocks.

## Gotchas
- `NEXT_PUBLIC_*` values are baked in at build time and passed as Docker build args.
- Cookies need the origin to match the backend's `SANCTUM_STATEFUL_DOMAINS` and `FRONTEND_URL`. Locally use `account.re.localsite:3742` (the API on `account-api.re.localsite` sets cookies on `SESSION_DOMAIN=.re.localsite` so this page can read `XSRF-TOKEN`). `next.config.ts` `allowedDevOrigins: ["*.re.localsite"]`.
- `NEXT_PUBLIC_APP_URL` is declared but unused.
- `README.md` here is the create-next-app boilerplate.

## Brand kit (2026-12-03)
- `components/Brand.tsx`: `BrandCard` (end-card preview: main colour background, accent bar/chip, logo or photo or initial, name, sample stat, tagline, contact, licence chip; loads the chosen Google font for the preview only), `ColorField`.
- Org Settings → **Brand** section (main colour moved here from Defaults, accent colour, font from `GET /brand/fonts`, tagline, live preview from the form; saved with the org settings form).
- Profile → **My details** + **My brand** (`components/MyBrand.tsx`, two cards, one state, each saves only its own keys to `PUT /profile/brand`). My details (every user, org member or not; products read it as `person` in any place): What you do (pill radio from `professions`; BRN + card expiry shown and sent only for Broker), name, social handle (@), phone, email, website; photo = avatar. My brand (look when working on your own): live preview, colours (`ColorField` swatch shows the `DEFAULT_PRIMARY`/`DEFAULT_SECONDARY` fallback while empty), font, tagline, optional logo upload/remove (`POST|DELETE /profile/brand/logo`).
