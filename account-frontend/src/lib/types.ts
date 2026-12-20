import type { SeatBand, SeatBreakdownLine } from "./seatPricing";

/** VAT: added on top (exclusive) or already in the price (inclusive). */
export type Vat = { label: string; rate: number; inclusive: boolean };

export type AccountLabel = "partner" | "demo";

export type User = {
  id: string;
  /** Admin-only tracking label (Partner / Demo). */
  label?: AccountLabel | null;
  /** Admin lists: set while suspended. */
  suspended_at?: string | null;
  name: string;
  email: string;
  avatar_url: string | null;
  timezone: string;
  email_verified_at: string | null;
  is_super_admin: boolean;
  created_at: string;
  updated_at: string;
};

export type OrgRole = "owner" | "admin" | "member";

export type Organization = {
  id: string;
  /** Admin-only tracking label (Partner / Demo). */
  label?: AccountLabel | null;
  /** Admin lists: set while suspended. */
  suspended_at?: string | null;
  name: string;
  slug: string;
  logo_url: string | null;
  website: string | null;
  contact_email: string | null;
  phone: string | null;
  address: string | null;
  city: string | null;
  /** RERA office registration number (digits; unique across orgs). */
  orn: string | null;
  trade_license_number: string | null;
  /** IANA timezone, default Asia/Dubai. */
  timezone: string;
  /** Hex colour (#RRGGBB) used by products for branded reports. */
  brand_color: string | null;
  /** Brand kit (products read it via GET product/brand). */
  brand_secondary_color?: string | null;
  brand_font?: string | null;
  brand_tagline?: string | null;
  created_by: string;
  created_at: string;
  updated_at: string;
  member_count?: number;
  pivot?: {
    role: OrgRole;
    joined_at: string;
  };
};

/**
 * What the caller may do in an org, from the backend's OrganizationPolicy
 * (GET /orgs/{slug} → permissions). Never re-derive these from the role.
 */
export type OrgPermissions = {
  view: boolean;
  update: boolean;
  manage_invites: boolean;
  manage_members: boolean;
  manage_product_access: boolean;
  manage_billing: boolean;
  delete: boolean;
  leave: boolean;
  /** The org is suspended: everything above except view/leave is false (read-only). */
  suspended?: boolean;
};

/** Minimal product reference used in org access lists. */
export type ProductRef = { id: string; slug: string; name: string };

/** A role a product declares (admin-editable). Exactly one is the default. */
/** A product assignment (member or invite): one seat. Roles inside a product are set in that product. */
export type ProductAssignment = ProductRef;

export type OrgMember = {
  id: string;
  org_id: string;
  user_id: string;
  role: OrgRole;
  joined_at: string;
  user: User;
  /** Products this member is assigned to in the org (one seat each), with the product role. */
  products: ProductAssignment[];
};

/** Per-product seat usage: assigned members + pending invites vs the plan's limit (null = unlimited). */
export type ProductSeats = {
  product: ProductRef;
  plan: { id: string; slug: string; name: string } | null;
  used: number;
  limit: number | null;
};

export type OrgInvite = {
  id: string;
  org_id: string;
  email: string;
  role: Exclude<OrgRole, "owner">;
  invited_by: string;
  accepted_at: string | null;
  expires_at: string;
  created_at: string;
  /** Products (+ product role) granted when the invite is accepted. */
  products: ProductAssignment[];
};

export type Product = {
  id: string;
  name: string;
  slug: string;
  description: string | null;
  redirect_url: string;
  tenant_redirect_url?: string | null;
  is_active: boolean;
  /** Only RE-Account super admins may sign in (e.g. re-data). */
  super_admin_only: boolean;
  created_at: string;
  updated_at: string;
  /** Admin endpoints only: rollup of the product's active plans vs Stripe. */
  stripe_sync_summary?: StripeSyncSummary;
};

export type StripeSyncStatus = "not_required" | "not_synced" | "out_of_sync" | "synced";

export type StripeSyncSummary = {
  status: "synced" | "needs_sync" | "not_required";
  synced: number;
  out_of_sync: number;
  not_synced: number;
};

export type Paginated<T> = {
  data: T[];
  current_page: number;
  last_page: number;
  total: number;
};

export type PlanScope = "personal" | "organization";

export type Plan = {
  id: string;
  product_id: string;
  name: string;
  slug: string;
  scope: PlanScope;
  /** Personal plans: the price. Org plans: the "from" price = total at `min_seats` (see `price_bands`). */
  price_cents: number;
  /** Org plans: graduated seat bands (null for personal plans). */
  price_bands: SeatBand[] | null;
  /** Org plans: fewest seats an org can buy. */
  min_seats: number;
  /** Billing currency (lowercase ISO code, super-admin setting). */
  currency: string;
  /** VAT as configured by the super admin; null when off. */
  vat: Vat | null;
  billing_period: string | null;
  is_active: boolean;
  /** Stripe Price this plan is billed with; null when not linked. */
  stripe_price_id: string | null;
  /** Free plans, or paid plans linked to a Stripe Price. */
  is_purchasable: boolean;
  /** Read-only: most seats an org can take (free org plans: the global FREE_ORG_MAX_SEATS cap; null = no cap). */
  max_seats: number | null;
  stripe_product_id?: string | null;
  /** Price/period/name vs the snapshot of what was last synced to Stripe. */
  stripe_sync_status: StripeSyncStatus;
  stripe_synced_at?: string | null;
  created_at: string;
  updated_at: string;
};

export type SubscriptionStatus = "active" | "trialing" | "past_due" | "unpaid" | "incomplete" | "canceled";

export type Subscription = {
  id: string;
  subscribable_type: string;
  subscribable_id: string;
  product_id: string;
  plan_id: string;
  status: SubscriptionStatus;
  started_at: string;
  canceled_at: string | null;
  /** null for free / complimentary subscriptions. */
  current_period_end: string | null;
  cancel_at_period_end: boolean;
  /** Backed by a Stripe subscription. */
  is_paid: boolean;
  plan: Plan;
  /** Plan it falls to at current_period_end when cancel_at_period_end. */
  next_plan: Plan | null;
  /** Org plans: purchased seats (the product's seat limit). null for personal plans. */
  quantity: number | null;
  /** Org plans: seats from the next renewal when a reduction is scheduled. */
  scheduled_quantity: number | null;
};

/** What a per-seat org change would do (POST /orgs/{slug}/subscription/preview). */
export type OrgChangePreview = {
  result: PlanChangeResult["result"];
  action:
    | "none"
    | "update_free"
    | "subscribe"
    | "add_product"
    | "add_seats"
    | "reduce_seats"
    | "keep_seats"
    | "downgrade"
    | "resume"
    | "change_plan";
  plan: Plan;
  quantity: number;
  current_quantity: number | null;
  /** What one more seat would add per period (the band difference). */
  unit_amount_cents: number;
  billing_period: string | null;
  /** The seat-band total for `quantity`, per billing period. */
  recurring_amount_cents: number;
  price_bands: SeatBand[];
  breakdown: SeatBreakdownLine[];
  min_seats: number;
  /** Part of amount_due_now_cents that is VAT (0 when off). */
  tax_now_cents: number;
  /** VAT on recurring_amount_cents. */
  recurring_tax_cents: number;
  /** A typed code: `now` = in amount_due_now (new subscription); `next_invoice` = from the next invoice. */
  coupon: (CouponSummary & { applies: "now" | "next_invoice" }) | null;
  vat: Vat | null;
  /** Charged right away (prorated for co-termed / added seats; full first period for Checkout). */
  amount_due_now_cents: number;
  currency: string;
  effective_at: string | null;
  /** The org's billing anniversary (next renewal), when it already has a subscription. */
  renews_at: string | null;
  /** Pass back on PUT so the charge equals the preview. */
  proration_date: number | null;
};

export type PlanChangeResult = {
  result: "changed" | "scheduled" | "resumed" | "checkout";
  checkout_url: string | null;
  subscription: Subscription | null;
  seats_used?: number;
  seat_limit?: number | null;
  seats_assigned?: number;
  pending_invites?: number;
  min_seats?: number;
};

export type CheckoutSessionInfo = {
  status: "complete" | "open" | "expired";
  subscription: Subscription | null;
  context: { type: "personal" | "organization"; org_slug: string | null; product: string };
};

// ---- Credits (super admin) ----

export type SeatCreditsMode = "per_seat" | "pooled";

export type CreditMeter = {
  label: string;
  product: string | null;
  /** Price (currency units) per 1 million of each usage field. */
  prices: Record<string, number>;
};

export type CreditSettings = {
  currency: string;
  credit_price: number;
  credits_per_price: number;
  seat_credits_mode: SeatCreditsMode;
  seat_credits_count: "seats_bought" | "members_assigned";
  credit_period: "billing_date" | "calendar";
  seat_increase_grant: "full" | "prorated" | "next_period";
  included_credits_expiry: { mode: "month_end" | "months" | "never"; months: number | null };
  purchased_credits_expiry_months: number | null;
  credits_enforced: boolean;
  /** Asking needs an available balance above this (post-paid: the answer is charged afterwards). */
  credit_ask_min_balance: number;
  ai_rate_per_minute: number;
  ai_rate_per_day: number;
  meters: Record<string, CreditMeter>;
  credit_packs: { credits: number; discount_percent: number }[];
  credit_requests_per_day: number;
  credit_alert_thresholds: number[];
};

export type CreditPlan = {
  id: string;
  name: string;
  slug: string;
  scope: PlanScope;
  price_cents: number;
  billing_period: string | null;
  is_active: boolean;
  included_credits: number;
  credits_per_seat: number;
  /** Billing currency (appended by the Plan model). */
  currency: string;
  product: { id: string; name: string; slug: string } | null;
};

export type CreditWalletKind = "org" | "seat" | "personal";

export type CreditWallet = {
  id: string;
  kind: CreditWalletKind;
  period: string | null;
  included_balance: number;
  purchased_balance: number;
  balance: number;
  updated_at: string | null;
  org: { id: string; name: string; slug: string } | null;
  user: { id: string; name: string; email: string } | null;
};

export type CreditLedgerEntry = {
  id: number;
  wallet_id: string;
  type: "grant" | "expire" | "usage" | "topup" | "adjust";
  bucket: "included" | "purchased";
  amount: number;
  balance_after: number;
  period: string | null;
  user: { id: string; name: string; email: string } | null;
  meta: Record<string, unknown> | null;
  created_at: string;
  /** The product that used the credits (usage rows). */
  product?: { id: string; name: string; slug: string } | null;
  /** The meter's label from Admin → Credits (e.g. "Studio AI"). */
  meter_label?: string | null;
};

// ---- Credits (people) ----

export type CreditHistoryRow = {
  id: number;
  type: "grant" | "expire" | "usage" | "topup" | "adjust";
  amount: number;
  balance_after: number | null;
  created_at: string;
  wallet: { kind: CreditWalletKind; user: string | null } | null;
  user: string | null;
  product: string | null;
};

export type CreditUsageRow = {
  user?: { id: string; name: string; email: string } | null;
  product?: { id: string; name: string; slug: string } | null;
  credits: number;
  count: number;
};

export type PoolLimit = { limit: number | null; is_default: boolean; used: number; remaining: number | null };

export type CreditBalanceView = {
  can_ask: boolean;
  enforced: boolean;
  context: "org" | "personal";
  balance: number;
  seat_balance: number | null;
  pool_balance: number | null;
  period: string;
  resets_at: string;
};

export type OrgCreditsManagerView = {
  view: "manager";
  period: string;
  period_start: string;
  resets_at: string;
  enforced: boolean;
  seat_credits_mode: "per_seat" | "pooled";
  seat_credits_count: "seats_bought" | "members_assigned";
  pool: { balance: number; included: number; purchased: number };
  seats: { user: { id: string; name: string; email: string } | null; balance: number }[];
  plans: {
    product: { id: string; name: string; slug: string } | null;
    plan: { id: string; name: string; slug: string };
    seats_bought: number | null;
    seats_assigned: number;
    included_credits: number;
    credits_per_seat: number;
  }[];
  balance: number;
  settings: { member_limit: number | null; alert_thresholds: number[]; alert_thresholds_custom: boolean };
  analytics: { daily: { day: string; credits: number }[]; monthly: { start: string; credits: number }[] };
  members: {
    user: { id: string; name: string; email: string } | null;
    role: string;
    seat_balance: number | null;
    /** Total used this credit month from their seat + the pool (matches "By member"). */
    used_this_period: number;
    /** used = the shared-pool part, which the limit counts. */
    pool_limit: PoolLimit;
  }[];
  usage_by_member: CreditUsageRow[];
  usage_by_product: CreditUsageRow[];
  history: CreditHistoryRow[];
};

export type CreditAnalytics = { daily: { day: string; credits: number }[]; monthly: { start: string; credits: number }[] };

export type OrgCreditsMemberView = { view: "member" } & CreditBalanceView & {
  period_start: string;
  used_this_period: number;
  pool_limit: PoolLimit | null;
  analytics: CreditAnalytics;
  history: CreditHistoryRow[];
};

export type OrgCreditsView = OrgCreditsManagerView | OrgCreditsMemberView;

export type ProfileCredits = CreditBalanceView & {
  period_start: string;
  settings: { alert_thresholds: number[]; alert_thresholds_custom: boolean };
  analytics: CreditAnalytics;
  usage_by_product: CreditUsageRow[];
  history: CreditHistoryRow[];
};

/** A checked discount code (POST /coupons/check, previews). */
export type CouponSummary = {
  code: string;
  name: string;
  description: string;
  percent_off: number | null;
  amount_off_cents: number | null;
  duration: "once" | "repeating" | "forever";
  duration_in_months: number | null;
  discount_cents: number | null;
};

/** Admin → Coupons row. */
export type Coupon = {
  id: string;
  code: string;
  name: string;
  note: string | null;
  percent_off: number | null;
  amount_off_cents: number | null;
  currency: string | null;
  duration: "once" | "repeating" | "forever";
  duration_in_months: number | null;
  scope: "all" | "personal" | "organization";
  applies_to: "subscriptions" | "credits" | "both";
  product_ids: string[] | null;
  plan_ids: string[] | null;
  credit_packs: number[] | null;
  max_redemptions: number | null;
  expires_at: string | null;
  is_active: boolean;
  require_card: boolean;
  times_redeemed: number;
  stripe_sync_status: "not_required" | "not_synced" | "out_of_sync" | "synced";
  stripe_coupon_id: string | null;
  stripe_promotion_code_id: string | null;
};
