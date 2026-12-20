<?php

namespace App\Services\Credits;

use App\Models\CreditLedgerEntry;
use App\Models\CreditLot;
use App\Models\CreditMemberLimit;
use App\Models\CreditUsageReport;
use App\Models\CreditWallet;
use App\Models\Organization;
use App\Models\OrgCreditSetting;
use App\Models\OrgMember;
use App\Models\OrgMemberProduct;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserCreditSetting;
use App\Services\Settings;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Credits (.project/plans/credits.md, phase 1). Post-paid: products report usage after the
 * work and the balance is deducted, even below zero; a balance <= 0 means "can't ask".
 *
 * Wallets: org pool (kind org), a member's monthly allowance in an org (kind seat, only in
 * the per_seat mode) and solo users (kind personal). Each has an included bucket (monthly
 * grants) and a purchased bucket (top-ups, phase 2). Every change writes a ledger row.
 *
 * Monthly grants come from the owner's entitled subscriptions, once per credit month:
 *   credit_period = billing_date (default): monthly from the subscription's billing date
 *     (Stripe current_period_end, else when it started), so a 15th purchase resets on the 15th;
 *     calendar: the 1st of each month (UTC). See cycle().
 *   org:      Σ plan.included_credits → pool, plus plan.credits_per_seat × seats, where seats =
 *             seats bought (subscription quantity, default) or members assigned (setting
 *             seat_credits_count). per_seat mode: each assigned member gets a seat wallet and
 *             bought-but-unassigned seats' credits go to the pool; pooled: all go to the pool.
 *   personal: Σ plan.included_credits + plan.credits_per_seat.
 * Grants run from `credits:grant` (scheduled) and lazily on any balance/usage call, so a
 * missed run never leaves anyone without credits. At a new month, unused included credits
 * expire per the setting included_credits_expiry (month_end, after N months as lots, or never); debt carries over.
 *
 * Spend order (Figma): seat allowance → pool included → pool purchased; whatever is left
 * goes negative on the member's seat wallet (or the pool / personal wallet without one).
 */
class CreditService
{
    public function __construct(private readonly Settings $settings) {}

    /**
     * The owner's current credit month: [key, start, resets_at].
     * billing_date: monthly steps from the anchor of the owner's oldest entitled subscription
     * (current_period_end when Stripe set one, else started_at, else created_at); a 31st anchor
     * gives Feb 28/29 then Mar 31. calendar (or no entitled subscription): the UTC month.
     *
     * @return array{key: string, start: Carbon, resets_at: Carbon}
     */
    public function cycle(Organization|User $owner): array
    {
        $now = now()->utc();
        $sub = $this->settings->get('credit_period') === 'billing_date'
            ? $this->entitled($owner)->sortBy(fn (Subscription $s) => [($s->started_at ?? $s->created_at)?->getTimestamp(), $s->id])->first()
            : null;
        $anchor = $sub ? ($sub->current_period_end ?? $sub->started_at ?? $sub->created_at)?->copy()->utc() : null;

        if (! $anchor) {
            $start = $now->copy()->startOfMonth();

            return ['key' => $start->format('Y-m'), 'start' => $start, 'resets_at' => $start->copy()->addMonth()];
        }

        // k = whole months from the anchor to now (negative when the anchor is in the future).
        $k = (int) floor($anchor->diffInMonths($now, false));
        while ($anchor->copy()->addMonthsNoOverflow($k)->gt($now)) {
            $k--;
        }
        while ($anchor->copy()->addMonthsNoOverflow($k + 1)->lte($now)) {
            $k++;
        }
        $start = $anchor->copy()->addMonthsNoOverflow($k);

        return ['key' => $start->format('Y-m-d'), 'start' => $start, 'resets_at' => $anchor->copy()->addMonthsNoOverflow($k + 1)];
    }

    // ---- Balance -------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    public function balance(User $user, ?Organization $org): array
    {
        $this->ensureGranted($user, $org);
        $cycle = $this->cycle($org ?? $user);

        if ($org) {
            $pool = $this->wallet(CreditWallet::ORG, $org->id, null);
            $seat = $this->findWallet(CreditWallet::SEAT, $org->id, $user->id);
            $seatBalance = $seat?->total();
            $poolBalance = $pool->total();
            $limit = $this->poolLimitFor($org, $user->id);
            $poolLeft = $limit['remaining'] === null ? $poolBalance : min($poolBalance, $limit['remaining']);
            $balance = round(($seatBalance ?? 0) + $poolLeft, 4);
        } else {
            $personal = $this->wallet(CreditWallet::PERSONAL, null, $user->id);
            $seatBalance = null;
            $poolBalance = null;
            $balance = $personal->total();
            $limit = null;
        }

        // Super admins own the platform (owner 2026-12-03): always allowed, never charged, and no
        // balance to show (their usage is still recorded in credit_usage_reports for analytics).
        if ($user->is_super_admin) {
            return [
                'can_ask' => true,
                'enforced' => (bool) $this->settings->get('credits_enforced'),
                'context' => $org ? 'org' : 'personal',
                'balance' => null,
                'seat_balance' => null,
                'pool_balance' => null,
                'period' => $cycle['key'],
                'resets_at' => $cycle['resets_at']->toJSON(),
                'pool_limit' => null,
                'unlimited' => true,
            ];
        }

        return [
            // Post-paid (owner 2026-11-23): ask while the balance is above the threshold setting
            // credit_ask_min_balance (default 0); the answer's cost is deducted afterwards, even
            // below zero. At or below the threshold: products show "out of credits" (402).
            'can_ask' => $balance > $this->askThreshold(),
            'enforced' => (bool) $this->settings->get('credits_enforced'),
            'context' => $org ? 'org' : 'personal',
            'balance' => $balance,
            'seat_balance' => $seatBalance,
            'pool_balance' => $poolBalance,
            'period' => $cycle['key'],
            'resets_at' => $cycle['resets_at']->toJSON(),
            'pool_limit' => $limit ? ['limit' => $limit['limit'], 'used' => $limit['used'], 'remaining' => $limit['remaining']] : null,
            'unlimited' => false,
        ];
    }

    /** Setting credit_ask_min_balance: asking needs a balance above this (default 0). */
    public function askThreshold(): float
    {
        return (float) ($this->settings->get('credit_ask_min_balance') ?? 0);
    }

    // ---- Per-member pool limits ------------------------------------------------

    /**
     * A member's pool limit this credit month: limit (null = unlimited, 0 = no access), whether it
     * is the org default, what they used from the pool since the month started, and what is left.
     *
     * @return array{limit: float|null, is_default: bool, used: float, remaining: float|null}
     */
    public function poolLimitFor(Organization $org, string $userId): array
    {
        $row = CreditMemberLimit::where('org_id', $org->id)->where('user_id', $userId)->first();
        $default = $this->orgSettings($org)['member_limit'];
        $limit = $row ? $row->monthly_limit : $default;
        $used = $this->poolUsed($org, $userId);

        return [
            'limit' => $limit, 'is_default' => $row === null, 'used' => $used,
            'remaining' => $limit === null ? null : round(max(0, $limit - $used), 4),
        ];
    }

    /** Credits this member took from the org pool in the current credit month. */
    private function poolUsed(Organization $org, string $userId): float
    {
        $pool = $this->findWallet(CreditWallet::ORG, $org->id, null);
        if (! $pool) {
            return 0.0;
        }

        $spent = (float) CreditLedgerEntry::where('wallet_id', $pool->id)->where('type', 'usage')
            ->where('user_id', $userId)->where('created_at', '>=', $this->cycle($org)['start'])->sum('amount');

        return $spent < 0 ? round(-$spent, 4) : 0.0;
    }

    /** Set (or with $mode default, clear) a member's monthly pool limit. */
    public function setPoolLimit(Organization $org, string $userId, string $mode, ?float $amount, ?string $by): void
    {
        if ($mode === 'default') {
            CreditMemberLimit::where('org_id', $org->id)->where('user_id', $userId)->delete();

            return;
        }
        $limit = match ($mode) {
            'unlimited' => null,
            'none' => 0.0,
            default => max(0, (float) $amount),
        };
        CreditMemberLimit::updateOrCreate(['org_id' => $org->id, 'user_id' => $userId], ['monthly_limit' => $limit, 'updated_by' => $by]);
    }

    // ---- Org-controlled settings (owners/admins) --------------------------------

    /**
     * The org's own credit settings: the default monthly limit per member (null = no limit, the
     * default) and the usage alert thresholds (the platform default until the org sets its own).
     *
     * @return array{member_limit: float|null, alert_thresholds: int[], alert_thresholds_custom: bool}
     */
    public function orgSettings(Organization $org): array
    {
        $row = OrgCreditSetting::find($org->id);
        $custom = $row && $row->alert_thresholds !== null;

        return [
            'member_limit' => $row?->member_limit,
            'alert_thresholds' => array_values(array_map('intval', $custom ? $row->alert_thresholds : (array) $this->settings->get('credit_alert_thresholds'))),
            'alert_thresholds_custom' => $custom,
        ];
    }

    /** @param array{member_limit?: float|null, alert_thresholds?: int[]|null} $data */
    public function updateOrgSettings(Organization $org, array $data, ?string $by): array
    {
        $row = OrgCreditSetting::firstOrNew(['org_id' => $org->id]);
        if (array_key_exists('member_limit', $data)) {
            $row->member_limit = $data['member_limit'] === null ? null : max(0, (float) $data['member_limit']);
        }
        if (array_key_exists('alert_thresholds', $data)) {
            $row->alert_thresholds = $data['alert_thresholds'] === null ? null
                : collect($data['alert_thresholds'])->map(fn ($t) => (int) $t)->filter(fn ($t) => $t >= 1 && $t <= 100)->unique()->sort()->values()->all();
        }
        $row->updated_by = $by;
        $row->save();

        return $this->orgSettings($org);
    }

    /**
     * Usage analytics for the org credits page: credits used per day this credit month, and per
     * credit month for the last six months (current included).
     *
     * @return array{daily: array, monthly: array}
     */
    private function orgAnalytics(array $walletIds, Organization|User $owner, ?string $onlyUserId = null): array
    {
        $cycle = $this->cycle($owner);
        $starts = collect(range(5, 0))->map(fn ($k) => $cycle['start']->copy()->subMonthsNoOverflow($k));
        $rows = CreditLedgerEntry::whereIn('wallet_id', $walletIds)->where('type', 'usage')
            ->when($onlyUserId, fn ($q, $uid) => $q->where('user_id', $uid))
            ->where('created_at', '>=', $starts->first())->get(['amount', 'created_at']);

        $daily = [];
        for ($d = $cycle['start']->copy()->startOfDay(); $d->lt($cycle['resets_at']); $d->addDay()) {
            $daily[$d->format('Y-m-d')] = 0.0;
        }
        foreach ($rows as $r) {
            $day = $r->created_at->copy()->utc()->format('Y-m-d');
            if (array_key_exists($day, $daily) && $r->created_at->gte($cycle['start'])) {
                $daily[$day] += -(float) $r->amount;
            }
        }

        $monthly = $starts->map(function (Carbon $start, $i) use ($starts, $cycle, $rows) {
            $end = $starts->get($i + 1) ?? $cycle['resets_at'];

            return [
                'start' => $start->toJSON(),
                'credits' => round(-(float) $rows->filter(fn ($r) => $r->created_at->gte($start) && $r->created_at->lt($end))->sum('amount'), 4) + 0.0,
            ];
        })->values()->all();

        return [
            'daily' => collect($daily)->map(fn ($c, $day) => ['day' => $day, 'credits' => round($c, 4) + 0.0])->values()->all(),
            'monthly' => $monthly,
        ];
    }

    // ---- Views for people (org credits page, profile card) -------------------

    /**
     * Org owners/admins: pool, seats, how seat credits work, usage this credit month by member and
     * by product, and the latest ledger rows.
     *
     * @return array<string, mixed>
     */
    public function orgOverview(Organization $org): array
    {
        $cycle = $this->cycle($org);
        $this->grantOrg($org, $cycle['key']);
        $pool = $this->wallet(CreditWallet::ORG, $org->id, null);
        $seats = CreditWallet::with('user:id,name,email')->where('kind', CreditWallet::SEAT)->where('org_id', $org->id)->get();
        $walletIds = [$pool->id, ...$seats->pluck('id')->all()];

        $plans = $this->entitled($org)->map(fn (Subscription $s) => [
            'product' => $s->product?->only(['id', 'name', 'slug']),
            'plan' => $s->plan->only(['id', 'name', 'slug']),
            'seats_bought' => $s->quantity,
            'seats_assigned' => OrgMemberProduct::where('org_id', $org->id)->where('product_id', $s->product_id)->count(),
            'included_credits' => (int) $s->plan->included_credits,
            'credits_per_seat' => (int) $s->plan->credits_per_seat,
        ])->values();

        // Each member's total use this credit month (seat + pool), the same numbers as "By member".
        $usedByMember = CreditLedgerEntry::whereIn('wallet_id', $walletIds)->where('type', 'usage')
            ->where('created_at', '>=', $cycle['start'])->groupBy('user_id')
            ->selectRaw('user_id, -sum(amount) as used')->pluck('used', 'user_id');

        return [
            'view' => 'manager',
            'period' => $cycle['key'],
            'period_start' => $cycle['start']->toJSON(),
            'resets_at' => $cycle['resets_at']->toJSON(),
            'enforced' => (bool) $this->settings->get('credits_enforced'),
            'seat_credits_mode' => $this->settings->get('seat_credits_mode'),
            'seat_credits_count' => $this->settings->get('seat_credits_count'),
            'pool' => ['balance' => $pool->total(), 'included' => $pool->included_balance, 'purchased' => $pool->purchased_balance],
            'seats' => $seats->map(fn (CreditWallet $w) => ['user' => $w->user?->only(['id', 'name', 'email']), 'balance' => $w->total()])->values(),
            'plans' => $plans,
            'balance' => round($pool->total() + $seats->sum(fn (CreditWallet $w) => $w->total()), 4),
            'settings' => $this->orgSettings($org),
            'analytics' => $this->orgAnalytics($walletIds, $org),
            'members' => OrgMember::with('user:id,name,email')->where('org_id', $org->id)->orderBy('joined_at')->get()
                ->map(fn (OrgMember $m) => [
                    'user' => $m->user?->only(['id', 'name', 'email']),
                    'role' => $m->role,
                    'seat_balance' => $seats->firstWhere('user_id', $m->user_id)?->total(),
                    // Total from seat + pool; pool_limit.used is the shared-pool part the limit counts.
                    'used_this_period' => round((float) ($usedByMember[$m->user_id] ?? 0), 4) + 0.0,
                    'pool_limit' => $this->poolLimitFor($org, $m->user_id),
                ])->values(),
            ...$this->usageAndHistory($walletIds, $cycle['start']),
        ];
    }

    /**
     * An org member (not owner/admin): only their own numbers. Their balance, limit, what they used
     * this credit month, their daily / monthly usage and their own usage rows; nothing about
     * other members or the pool's other movements.
     *
     * @return array<string, mixed>
     */
    public function memberOverview(Organization $org, User $user): array
    {
        $b = $this->balance($user, $org);
        $cycle = $this->cycle($org);
        $walletIds = CreditWallet::where('org_id', $org->id)->pluck('id')->all();
        $mine = CreditLedgerEntry::whereIn('wallet_id', $walletIds)->where('type', 'usage')->where('user_id', $user->id);
        $used = -(float) (clone $mine)->where('created_at', '>=', $cycle['start'])->sum('amount');
        $products = Product::pluck('name', 'id');

        // Members see their own allowance, not the org's wallets: no pool or seat balances.
        unset($b['pool_balance'], $b['seat_balance']);

        return ['view' => 'member', 'period_start' => $cycle['start']->toJSON(), 'used_this_period' => round($used, 4) + 0.0] + $b + [
            'analytics' => $this->orgAnalytics($walletIds, $org, $user->id),
            'history' => (clone $mine)->orderByDesc('id')->limit(100)->get()->map(fn (CreditLedgerEntry $e) => [
                'id' => $e->id, 'type' => $e->type, 'amount' => $e->amount, 'balance_after' => null,
                'created_at' => $e->created_at?->toJSON(), 'wallet' => null, 'user' => null,
                'product' => $e->product_id ? $products->get($e->product_id) : null,
            ])->all(),
        ];
    }

    /**
     * A solo user's credits (profile card): balance, credit month, analytics, alert settings and history.
     *
     * @return array<string, mixed>
     */
    public function personalOverview(User $user): array
    {
        $b = $this->balance($user, null);
        $wallet = $this->wallet(CreditWallet::PERSONAL, null, $user->id);
        $cycle = $this->cycle($user);

        return $b + ['period_start' => $cycle['start']->toJSON(), 'settings' => $this->userSettings($user), 'analytics' => $this->orgAnalytics([$wallet->id], $user)]
            + $this->usageAndHistory([$wallet->id], $cycle['start']);
    }

    /** @return array{alert_thresholds: int[], alert_thresholds_custom: bool} */
    public function userSettings(User $user): array
    {
        $row = UserCreditSetting::find($user->id);
        $custom = $row && $row->alert_thresholds !== null;

        return [
            'alert_thresholds' => array_values(array_map('intval', $custom ? $row->alert_thresholds : (array) $this->settings->get('credit_alert_thresholds'))),
            'alert_thresholds_custom' => $custom,
        ];
    }

    /** @param int[]|null $thresholds null = back to the platform default, [] = no alerts */
    public function updateUserSettings(User $user, ?array $thresholds): array
    {
        UserCreditSetting::updateOrCreate(['user_id' => $user->id], [
            'alert_thresholds' => $thresholds === null ? null
                : collect($thresholds)->map(fn ($t) => (int) $t)->filter(fn ($t) => $t >= 1 && $t <= 100)->unique()->sort()->values()->all(),
        ]);

        return $this->userSettings($user);
    }

    /** @return array{usage_by_member: array, usage_by_product: array, history: array} */
    private function usageAndHistory(array $walletIds, Carbon $since): array
    {
        $usage = CreditLedgerEntry::whereIn('wallet_id', $walletIds)->where('type', 'usage')->where('created_at', '>=', $since)->get();
        $users = User::whereIn('id', $usage->pluck('user_id')->filter()->unique())->get(['id', 'name', 'email'])->keyBy('id');
        $products = Product::whereIn('id', $usage->pluck('product_id')->filter()->unique())->get(['id', 'name', 'slug'])->keyBy('id');

        $byMember = $usage->groupBy('user_id')->map(fn ($rows, $uid) => [
            'user' => $users->get($uid)?->only(['id', 'name', 'email']),
            'credits' => round(-$rows->sum('amount'), 4),
            'count' => $rows->pluck('usage_report_id')->unique()->count(),
        ])->sortByDesc('credits')->values();
        $byProduct = $usage->groupBy('product_id')->map(fn ($rows, $pid) => [
            'product' => $products->get($pid)?->only(['id', 'name', 'slug']),
            'credits' => round(-$rows->sum('amount'), 4),
            'count' => $rows->pluck('usage_report_id')->unique()->count(),
        ])->sortByDesc('credits')->values();

        $history = CreditLedgerEntry::whereIn('wallet_id', $walletIds)->orderByDesc('id')->limit(100)->get();
        $hUsers = User::whereIn('id', $history->pluck('user_id')->filter()->unique())->get(['id', 'name'])->keyBy('id');
        $hProducts = Product::whereIn('id', $history->pluck('product_id')->filter()->unique())->get(['id', 'name'])->keyBy('id');
        $wallets = CreditWallet::with('user:id,name')->whereIn('id', $walletIds)->get()->keyBy('id');

        return [
            'usage_by_member' => $byMember->all(),
            'usage_by_product' => $byProduct->all(),
            'history' => $history->map(fn (CreditLedgerEntry $e) => [
                'id' => $e->id, 'type' => $e->type, 'amount' => $e->amount, 'balance_after' => $e->balance_after,
                'created_at' => $e->created_at?->toJSON(),
                'wallet' => ($w = $wallets->get($e->wallet_id)) ? ['kind' => $w->kind, 'user' => $w->user?->name] : null,
                'user' => $e->user_id ? $hUsers->get($e->user_id)?->name : null,
                'product' => $e->product_id ? $hProducts->get($e->product_id)?->name : null,
            ])->all(),
        ];
    }

    // ---- Usage ---------------------------------------------------------------

    /**
     * Deduct a product's usage. Idempotent per (product, key): a repeat returns the first
     * result with duplicate=true and deducts nothing.
     *
     * @param  array<string, mixed>  $usage
     * @return array<string, mixed>
     */
    public function recordUsage(Product $product, User $user, ?Organization $org, string $meter, array $usage, string $key, ?Carbon $occurredAt = null): array
    {
        $existing = CreditUsageReport::where('product_id', $product->id)->where('idempotency_key', $key)->first();
        if ($existing) {
            return ['duplicate' => true, 'charged' => $user->is_super_admin ? 0.0 : $existing->credits] + $this->balance($user, $org);
        }

        $credits = $this->price($product, $meter, $usage);
        $this->ensureGranted($user, $org);

        try {
            DB::transaction(function () use ($product, $user, $org, $meter, $usage, $key, $credits, $occurredAt) {
                $report = CreditUsageReport::create([
                    'product_id' => $product->id, 'idempotency_key' => $key, 'user_id' => $user->id,
                    'org_id' => $org?->id, 'meter' => $meter, 'usage' => $usage, 'credits' => $credits,
                    'occurred_at' => $occurredAt,
                ]);
                // Super admins are never charged: the report (with its priced credits) is kept for
                // analytics, nothing is deducted from any wallet (personal or org).
                if ($credits > 0 && ! $user->is_super_admin) {
                    $this->deduct($report, $product, $user, $org, $credits);
                }
            });
        } catch (QueryException $e) {
            // Two identical reports racing: the unique key let one in.
            if (CreditUsageReport::where('product_id', $product->id)->where('idempotency_key', $key)->exists()) {
                return $this->recordUsage($product, $user, $org, $meter, $usage, $key, $occurredAt);
            }
            throw $e;
        }

        if ($user->is_super_admin) {
            return ['duplicate' => false, 'charged' => 0.0] + $this->balance($user, $org);
        }

        app(CreditAlerts::class)->check($org ?? $user);

        return ['duplicate' => false, 'charged' => $credits] + $this->balance($user, $org);
    }

    /**
     * Credits for a usage report: Σ field/1M × price (currency units), converted with the
     * feel setting (credit_price buys credits_per_price credits). Unknown fields cost 0.
     *
     * @param  array<string, mixed>  $usage
     */
    public function price(Product $product, string $meter, array $usage): float
    {
        $meters = (array) $this->settings->get('meters');
        $m = $meters[$meter] ?? null;
        if (! is_array($m)) {
            throw new CreditException('unknown_meter', "Unknown meter \"{$meter}\".");
        }
        if (! empty($m['product']) && $m['product'] !== $product->slug) {
            throw new CreditException('meter_not_for_product', "Meter \"{$meter}\" belongs to another product.");
        }

        $money = 0.0;
        foreach ((array) ($m['prices'] ?? []) as $field => $price) {
            $qty = $usage[$field] ?? 0;
            if (is_numeric($qty) && $qty > 0) {
                $money += ($qty / 1_000_000) * (float) $price;
            }
        }

        $perCredit = (float) $this->settings->get('credit_price') / max((float) $this->settings->get('credits_per_price'), 1e-9);

        return round($money / $perCredit, 4);
    }

    private function deduct(CreditUsageReport $report, Product $product, User $user, ?Organization $org, float $credits): void
    {
        // Lock order everywhere: pool/personal first, then seat.
        if ($org) {
            $pool = $this->lockedWallet(CreditWallet::ORG, $org->id, null);
            $seat = $this->findWallet(CreditWallet::SEAT, $org->id, $user->id, lock: true);
            $sources = array_values(array_filter([[$seat, 'included'], [$pool, 'included'], [$pool, 'purchased']], fn ($s) => $s[0] !== null));
            $debtor = $seat ?? $pool;
        } else {
            $personal = $this->lockedWallet(CreditWallet::PERSONAL, null, $user->id);
            $sources = [[$personal, 'included'], [$personal, 'purchased']];
            $debtor = $personal;
        }

        // A member's pool limit caps what they may take from the pool this month.
        $poolCap = $org ? $this->poolLimitFor($org, $user->id)['remaining'] : null;
        $left = $credits;
        $taken = []; // wallet id => [wallet, bucket => amount]
        foreach ($sources as [$wallet, $bucket]) {
            $available = max(0, (float) $wallet->{$bucket.'_balance'});
            if ($org && $wallet->kind === CreditWallet::ORG && $poolCap !== null) {
                $available = min($available, $poolCap);
            }
            $take = min($available, $left);
            if ($take > 0) {
                $taken[] = [$wallet, $bucket, $take];
                $left = round($left - $take, 4);
                if ($org && $wallet->kind === CreditWallet::ORG && $poolCap !== null) {
                    $poolCap = round($poolCap - $take, 4);
                }
            }
            if ($left <= 0) {
                break;
            }
        }
        if ($left > 0) {
            $taken[] = [$debtor, 'included', $left]; // post-paid overshoot (OpenAI-style negative)
        }

        foreach ($taken as [$wallet, $bucket, $amount]) {
            $this->consumeLots($wallet, $amount, $bucket);
            $this->post($wallet, 'usage', $bucket, -$amount, [
                'product_id' => $product->id, 'user_id' => $user->id, 'usage_report_id' => $report->id,
                'meta' => ['meter' => $report->meter],
            ]);
        }
    }

    // ---- Purchased credits (top-ups) ------------------------------------------

    /**
     * Add purchased credits to an org pool or a solo wallet, as a lot that expires after the
     * setting purchased_credits_expiry_months (null = never). Idempotent per reference.
     *
     * @return bool false when this reference was already credited
     */
    public function addPurchased(Organization|User $owner, float $credits, string $source, string $reference, array $meta = []): bool
    {
        if (CreditLot::where('reference', $reference)->exists()) {
            return false;
        }

        return DB::transaction(function () use ($owner, $credits, $source, $reference, $meta) {
            $wallet = $owner instanceof Organization
                ? $this->lockedWallet(CreditWallet::ORG, $owner->id, null)
                : $this->lockedWallet(CreditWallet::PERSONAL, null, $owner->id);
            if (CreditLot::where('reference', $reference)->lockForUpdate()->exists()) {
                return false;
            }
            $months = $this->settings->get('purchased_credits_expiry_months');
            $expires = $months ? now()->addMonthsNoOverflow((int) $months) : null;
            CreditLot::create([
                'wallet_id' => $wallet->id, 'source' => $source, 'reference' => $reference,
                'credits' => $credits, 'remaining' => $credits, 'expires_at' => $expires, 'meta' => $meta ?: null,
            ]);
            $this->post($wallet, $source, 'purchased', $credits, [
                'user_id' => $meta['user_id'] ?? null,
                'idempotency_key' => "{$source}:{$reference}",
                'meta' => array_filter($meta + ['expires_at' => $expires?->toJSON()], fn ($v) => $v !== null) ?: null,
            ]);

            return true;
        });
    }

    /**
     * Expire purchased lots past their date (only when the expiry setting is set): what is left of
     * each lot leaves the purchased bucket with an `expire` ledger row. Returns lots expired.
     */
    public function expirePurchased(): int
    {
        // Each kind of lot expires only while its setting still says it expires after N months.
        $buckets = array_keys(array_filter([
            'purchased' => (bool) $this->settings->get('purchased_credits_expiry_months'),
            'included' => ($this->settings->get('included_credits_expiry')['mode'] ?? null) === 'months',
        ]));
        if ($buckets === []) {
            return 0;
        }
        $count = 0;
        $due = CreditLot::whereIn('bucket', $buckets)->whereNotNull('expires_at')->where('expires_at', '<=', now())->whereNull('expired_at')->orderBy('id')->pluck('id');
        foreach ($due as $id) {
            DB::transaction(function () use ($id, &$count) {
                $lot = CreditLot::lockForUpdate()->find($id);
                if (! $lot || $lot->expired_at) {
                    return;
                }
                $wallet = CreditWallet::lockForUpdate()->find($lot->wallet_id);
                $bucket = $lot->bucket ?: 'purchased';
                $amount = $wallet ? round(min($lot->remaining, max(0, $wallet->{$bucket.'_balance'})), 4) : 0;
                if ($wallet && $amount > 0) {
                    $this->post($wallet, 'expire', $bucket, -$amount, [
                        'idempotency_key' => "expire-lot:{$lot->id}",
                        'meta' => ['lot' => $lot->id, 'source' => $lot->source, 'expired_on' => $lot->expires_at->toJSON()],
                    ]);
                }
                $lot->forceFill(['remaining' => 0, 'expired_at' => now()])->save();
                $count++;
            });
        }

        return $count;
    }

    /**
     * Super-admin manual adjustment on an org pool or a solo wallet, with a reason (ledger type
     * `adjust`). A grant becomes a purchased lot (expiry setting applies); a deduction takes
     * purchased credits first, then included, and may go below zero.
     */
    public function adjust(Organization|User $owner, float $amount, string $reason, User $admin): void
    {
        $meta = ['reason' => $reason, 'by' => $admin->id, 'by_name' => $admin->name];
        if ($amount > 0) {
            $this->addPurchased($owner, $amount, 'adjust', 'adjust:'.Str::uuid(), $meta);

            return;
        }
        DB::transaction(function () use ($owner, $amount, $meta) {
            $wallet = $owner instanceof Organization
                ? $this->lockedWallet(CreditWallet::ORG, $owner->id, null)
                : $this->lockedWallet(CreditWallet::PERSONAL, null, $owner->id);
            $left = round(-$amount, 4);
            $fromPurchased = round(min($left, max(0, $wallet->purchased_balance)), 4);
            if ($fromPurchased > 0) {
                $this->consumeLots($wallet, $fromPurchased, 'purchased');
                $this->post($wallet, 'adjust', 'purchased', -$fromPurchased, ['meta' => $meta]);
                $left = round($left - $fromPurchased, 4);
            }
            if ($left > 0) {
                $this->consumeLots($wallet, $left, 'included');
                $this->post($wallet, 'adjust', 'included', -$left, ['meta' => $meta]);
            }
        });
    }

    /** Spending from a bucket uses its lots that expire first (buckets without lots: no-op). */
    private function consumeLots(CreditWallet $wallet, float $amount, string $bucket = 'purchased'): void
    {
        $lots = CreditLot::where('wallet_id', $wallet->id)->where('bucket', $bucket)->where('remaining', '>', 0)->whereNull('expired_at')
            ->orderByRaw('case when expires_at is null then 1 else 0 end')->orderBy('expires_at')->orderBy('id')
            ->lockForUpdate()->get();
        foreach ($lots as $lot) {
            if ($amount <= 0) {
                break;
            }
            $take = min($lot->remaining, $amount);
            $lot->remaining = round($lot->remaining - $take, 4);
            $lot->save();
            $amount = round($amount - $take, 4);
        }
    }

    // ---- Grants --------------------------------------------------------------

    /** Make sure this period's grants exist for the wallets a balance/usage call touches. */
    public function ensureGranted(User $user, ?Organization $org): void
    {
        if ($org) {
            $period = $this->cycle($org)['key'];
            $this->grantOrg($org, $period);
            $this->ensureSeat($org, $user->id, $period);
        } else {
            $this->grantPersonal($user, $this->cycle($user)['key']);
        }
    }

    /** Grant every org and personal subscriber for the period (the scheduled job). */
    public function grantAll(): array
    {
        $orgs = 0;
        $users = 0;
        $owners = Subscription::query()->select('subscribable_type', 'subscribable_id')->distinct()->get();
        foreach ($owners as $row) {
            if ($row->subscribable_type === Organization::class && ($org = Organization::find($row->subscribable_id))) {
                $this->grantOrg($org, $this->cycle($org)['key']);
                $orgs++;
            } elseif ($row->subscribable_type === User::class && ($user = User::find($row->subscribable_id))) {
                $this->grantPersonal($user, $this->cycle($user)['key']);
                $users++;
            }
        }

        return ['orgs' => $orgs, 'users' => $users];
    }

    public function grantOrg(Organization $org, string $period): void
    {
        $existing = $this->findWallet(CreditWallet::ORG, $org->id, null);
        if ($existing && $existing->period === $period) {
            return;
        }

        DB::transaction(function () use ($org, $period) {
            $pool = $this->lockedWallet(CreditWallet::ORG, $org->id, null);
            if ($pool->period === $period) {
                return;
            }
            $pooled = $this->settings->get('seat_credits_mode') === 'pooled';
            $bought = $this->settings->get('seat_credits_count') === 'seats_bought';
            $poolGrant = 0;
            $seatGrants = [];
            $lines = [];
            foreach ($this->entitled($org) as $sub) {
                $plan = $sub->plan;
                $poolGrant += (int) $plan->included_credits;
                $assigned = OrgMemberProduct::where('org_id', $org->id)->where('product_id', $sub->product_id)->pluck('user_id');
                // Seats bought = the subscription quantity (no quantity → the assigned members).
                $seats = $bought && $sub->quantity !== null ? (int) $sub->quantity : $assigned->count();
                if ($pooled) {
                    $poolGrant += (int) $plan->credits_per_seat * $seats;
                } else {
                    foreach ($assigned as $uid) {
                        $seatGrants[$uid] = ($seatGrants[$uid] ?? 0) + (int) $plan->credits_per_seat;
                    }
                    // Bought but unassigned seats: their credits go to the pool (nothing paid for is lost).
                    $poolGrant += (int) $plan->credits_per_seat * max(0, $seats - $assigned->count());
                }
                $lines[] = ['plan' => $plan->slug, 'included' => (int) $plan->included_credits, 'per_seat' => (int) $plan->credits_per_seat, 'seats' => $seats, 'assigned' => $assigned->count()];
                DB::table('credit_seat_grants')->updateOrInsert(
                    ['org_id' => $org->id, 'product_id' => $sub->product_id, 'period' => $period],
                    ['seats' => $seats, 'created_at' => now(), 'updated_at' => now()],
                );
            }

            $this->rollOver($pool, $period);
            $this->grant($pool, $period, $poolGrant, ['plans' => $lines, 'mode' => $pooled ? 'pooled' : 'per_seat', 'count' => $bought ? 'seats_bought' : 'members_assigned']);

            // Every seat wallet of the org moves to the new period (expired even when it gets nothing now).
            $seatIds = CreditWallet::where('kind', CreditWallet::SEAT)->where('org_id', $org->id)->pluck('user_id')->all();
            foreach (array_unique([...array_keys($seatGrants), ...$seatIds]) as $uid) {
                $this->grantSeat($org->id, (string) $uid, $period, $seatGrants[$uid] ?? 0);
            }
        });
    }

    /**
     * Seats bought mid-month (seats_bought mode; setting seat_increase_grant): the seats above what
     * this credit month already granted get credits now, in full or prorated for the rest of the
     * month, into the org pool (new seats start unassigned). Removals never take credits back.
     * Idempotent: the granted seat count only goes up. Called after a successful quantity increase.
     */
    public function grantSeatIncrease(Subscription $sub, ?int $previousQuantity): float
    {
        $mode = $this->settings->get('seat_increase_grant');
        $org = $sub->subscribable;
        if ($mode === 'next_period' || ! $org instanceof Organization || ! $sub->isEntitled()
            || $this->settings->get('seat_credits_count') !== 'seats_bought' || $sub->quantity === null) {
            return 0.0;
        }
        $cycle = $this->cycle($org);
        $pool = $this->findWallet(CreditWallet::ORG, $org->id, null);
        if (! $pool || $pool->period !== $cycle['key']) {
            return 0.0; // this month isn't granted yet: the next grant counts every bought seat
        }
        $perSeat = (int) ($sub->plan?->credits_per_seat ?? 0);

        return DB::transaction(function () use ($sub, $org, $cycle, $previousQuantity, $perSeat, $mode) {
            $this->lockedWallet(CreditWallet::ORG, $org->id, null);
            $row = DB::table('credit_seat_grants')->where(['org_id' => $org->id, 'product_id' => $sub->product_id, 'period' => $cycle['key']])->lockForUpdate()->first();
            $granted = $row ? (int) $row->seats : (int) ($previousQuantity ?? $sub->quantity);
            $extra = (int) $sub->quantity - $granted;
            if ($extra <= 0) {
                return 0.0;
            }
            DB::table('credit_seat_grants')->updateOrInsert(
                ['org_id' => $org->id, 'product_id' => $sub->product_id, 'period' => $cycle['key']],
                ['seats' => (int) $sub->quantity, 'updated_at' => now(), 'created_at' => $row->created_at ?? now()],
            );
            $credits = $extra * $perSeat;
            if ($mode === 'prorated') {
                $total = max(1, $cycle['resets_at']->getTimestamp() - $cycle['start']->getTimestamp());
                $credits = round($credits * max(0, $cycle['resets_at']->getTimestamp() - now()->getTimestamp()) / $total, 4);
            }
            if ($credits > 0) {
                $pool = $this->lockedWallet(CreditWallet::ORG, $org->id, null);
                $this->post($pool, 'grant', 'included', $credits, [
                    'period' => $cycle['key'],
                    'product_id' => $sub->product_id,
                    'idempotency_key' => "seats:{$org->id}:{$sub->product_id}:{$cycle['key']}:{$sub->quantity}",
                    'meta' => ['seat_increase' => ['from' => $granted, 'to' => (int) $sub->quantity, 'mode' => $mode, 'per_seat' => $perSeat]],
                ]);
                $this->includedLot($pool, $credits, "seats:{$org->id}:{$sub->product_id}:{$cycle['key']}:{$sub->quantity}");
            }

            return (float) $credits;
        });
    }

    /**
     * A member who got a seat after this period's org grant gets their allowance now (per_seat +
     * members_assigned). With seats_bought, an unassigned seat's credits already went to the pool
     * this period, so the new member spends from the pool until the next period (no double grant).
     */
    private function ensureSeat(Organization $org, string $userId, string $period): void
    {
        if ($this->settings->get('seat_credits_mode') === 'pooled' || $this->settings->get('seat_credits_count') === 'seats_bought') {
            return;
        }
        $seat = $this->findWallet(CreditWallet::SEAT, $org->id, $userId);
        if ($seat && $seat->period === $period) {
            return;
        }
        if (! OrgMember::where('org_id', $org->id)->where('user_id', $userId)->exists()) {
            return;
        }
        $amount = 0;
        foreach ($this->entitled($org) as $sub) {
            if (OrgMemberProduct::where('org_id', $org->id)->where('user_id', $userId)->where('product_id', $sub->product_id)->exists()) {
                $amount += (int) $sub->plan->credits_per_seat;
            }
        }
        if ($amount > 0 || $seat) {
            DB::transaction(function () use ($org, $userId, $period, $amount) {
                $this->lockedWallet(CreditWallet::ORG, $org->id, null); // lock order
                $this->grantSeat($org->id, $userId, $period, $amount);
            });
        }
    }

    private function grantSeat(string $orgId, string $userId, string $period, int $amount): void
    {
        $seat = $this->lockedWallet(CreditWallet::SEAT, $orgId, $userId);
        if ($seat->period === $period) {
            return;
        }
        $this->rollOver($seat, $period);
        $this->grant($seat, $period, $amount);
    }

    public function grantPersonal(User $user, string $period): void
    {
        $existing = $this->findWallet(CreditWallet::PERSONAL, null, $user->id);
        if ($existing && $existing->period === $period) {
            return;
        }
        DB::transaction(function () use ($user, $period) {
            $wallet = $this->lockedWallet(CreditWallet::PERSONAL, null, $user->id);
            if ($wallet->period === $period) {
                return;
            }
            $amount = 0;
            $lines = [];
            foreach ($this->entitled($user) as $sub) {
                $amount += (int) $sub->plan->included_credits + (int) $sub->plan->credits_per_seat;
                $lines[] = ['plan' => $sub->plan->slug, 'included' => (int) $sub->plan->included_credits, 'per_seat' => (int) $sub->plan->credits_per_seat];
            }
            $this->rollOver($wallet, $period);
            $this->grant($wallet, $period, $amount, ['plans' => $lines]);
        });
    }

    /** New period: in month_end mode unused included credits expire. Debt stays. */
    private function rollOver(CreditWallet $wallet, string $period): void
    {
        $mode = $this->settings->get('included_credits_expiry')['mode'] ?? 'month_end';
        if ($wallet->period !== null && $mode === 'month_end' && $wallet->included_balance > 0) {
            $this->closeIncludedLots($wallet);
            $this->post($wallet, 'expire', 'included', -$wallet->included_balance, [
                'period' => $wallet->period,
                'idempotency_key' => "expire:{$wallet->id}:{$wallet->period}",
            ]);
        }
    }

    private function grant(CreditWallet $wallet, string $period, int $amount, array $meta = []): void
    {
        if ($amount > 0) {
            $this->post($wallet, 'grant', 'included', $amount, [
                'period' => $period,
                'idempotency_key' => "grant:{$wallet->id}:{$period}",
                'meta' => $meta ?: null,
            ]);
            $this->includedLot($wallet, $amount, "grant:{$wallet->id}:{$period}");
        }
        $wallet->period = $period;
        $wallet->save();
    }

    /**
     * In "months" expiry mode a monthly grant is a lot that expires N months after it was added
     * (the expiry job removes what is left). Other modes: no lot.
     */
    private function includedLot(CreditWallet $wallet, float $amount, string $reference): void
    {
        $exp = (array) $this->settings->get('included_credits_expiry');
        if (($exp['mode'] ?? null) !== 'months' || empty($exp['months']) || CreditLot::where('reference', $reference)->exists()) {
            return;
        }
        CreditLot::create([
            'wallet_id' => $wallet->id, 'bucket' => 'included', 'source' => 'grant', 'reference' => $reference,
            'credits' => $amount, 'remaining' => $amount, 'expires_at' => now()->addMonthsNoOverflow((int) $exp['months']),
        ]);
    }

    /** The month-end expiry empties the included bucket: its lots (from an earlier months mode) close too. */
    private function closeIncludedLots(CreditWallet $wallet): void
    {
        CreditLot::where('wallet_id', $wallet->id)->where('bucket', 'included')->whereNull('expired_at')
            ->update(['remaining' => 0, 'expired_at' => now()]);
    }

    // ---- Helpers -------------------------------------------------------------

    /** Write a ledger row and move the wallet's bucket (call inside a transaction, wallet locked). */
    private function post(CreditWallet $wallet, string $type, string $bucket, float $amount, array $extra = []): void
    {
        $column = $bucket.'_balance';
        $wallet->{$column} = round((float) $wallet->{$column} + $amount, 4);
        $wallet->save();
        CreditLedgerEntry::create([
            'wallet_id' => $wallet->id, 'type' => $type, 'bucket' => $bucket,
            'amount' => round($amount, 4), 'balance_after' => $wallet->total(),
        ] + $extra);
    }

    /** @return Collection<int, Subscription> entitled subscriptions with their plan */
    private function entitled(Organization|User $owner): Collection
    {
        return $owner->subscriptions()->with('plan')->get()->filter(fn (Subscription $s) => $s->isEntitled() && $s->plan !== null)->values();
    }

    private function findWallet(string $kind, ?string $orgId, ?string $userId, bool $lock = false): ?CreditWallet
    {
        $q = CreditWallet::where('owner_key', CreditWallet::ownerKey($kind, $orgId, $userId));

        return $lock ? $q->lockForUpdate()->first() : $q->first();
    }

    /** The wallet, created empty if missing. */
    private function wallet(string $kind, ?string $orgId, ?string $userId): CreditWallet
    {
        return $this->findWallet($kind, $orgId, $userId)
            ?? CreditWallet::firstOrCreate(
                ['owner_key' => CreditWallet::ownerKey($kind, $orgId, $userId)],
                ['kind' => $kind, 'org_id' => $orgId, 'user_id' => $userId],
            );
    }

    private function lockedWallet(string $kind, ?string $orgId, ?string $userId): CreditWallet
    {
        $this->wallet($kind, $orgId, $userId);

        return $this->findWallet($kind, $orgId, $userId, lock: true);
    }
}
