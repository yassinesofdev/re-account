<?php

namespace App\Services\Credits;

use App\Models\Coupon;
use App\Models\Organization;
use App\Models\User;
use App\Services\Billing\BillingService;
use App\Services\Billing\StripeGateway;
use App\Services\Billing\Vat;
use App\Services\Coupons\CouponService;
use App\Services\Settings;
use Illuminate\Support\Str;
use Stripe\Checkout\Session;

/**
 * Credit top-ups: one-off Stripe Checkout (mode=payment). Packs and prices are settings
 * (credit_packs + the credit price). The webhook (or the return page) credits the purchased
 * bucket once the session is paid; the Checkout Session id is the idempotency reference.
 * Solo users buy for themselves; org owners/admins for the org pool.
 */
class CreditTopUps
{
    public const KIND = 'credit_topup';

    public function __construct(
        private readonly Settings $settings,
        private readonly BillingService $billing,
        private readonly StripeGateway $stripe,
        private readonly CreditService $credits,
    ) {}

    /**
     * Prices are before tax; `vat` ({label, rate, inclusive}, null when off) tells the picker whether
     * VAT is added on top or already included.
     *
     * @return array{currency: string, stripe_configured: bool, vat: ?array, packs: array<int, array<string, mixed>>}
     */
    public function packs(): array
    {
        $currency = $this->settings->currency();
        $unit = (float) $this->settings->get('credit_price') / max((float) $this->settings->get('credits_per_price'), 1e-9);
        $packs = [];
        foreach ((array) $this->settings->get('credit_packs') as $i => $p) {
            $credits = (int) ($p['credits'] ?? 0);
            $discount = (float) ($p['discount_percent'] ?? 0);
            $full = (int) round($credits * $unit * 100); // minor units (2-decimal currencies)
            $packs[] = [
                'index' => $i, 'credits' => $credits, 'discount_percent' => $discount,
                'amount_minor' => (int) round($full * (1 - $discount / 100)), 'full_amount_minor' => $full,
            ];
        }

        return ['currency' => $currency, 'stripe_configured' => $this->billing->isAvailable(), 'vat' => app(Vat::class)->present(), 'packs' => $packs];
    }

    /** Stripe's smallest charge for the billing currency, in minor units (config/billing.php, from Stripe's docs). */
    public function minChargeMinor(): int
    {
        $table = (array) config('billing.min_charge_minor', []);

        return (int) ($table[$this->settings->currency()] ?? config('billing.min_charge_default', 50));
    }

    public function checkout(Organization|User $owner, int $packIndex, User $actor, ?string $couponCode = null): string
    {
        $pack = collect($this->packs()['packs'])->firstWhere('index', $packIndex);
        if (! $pack || $pack['amount_minor'] < $this->minChargeMinor()) {
            throw new CreditException('unknown_pack', 'That credit pack is not available.');
        }

        $isOrg = $owner instanceof Organization;
        $return = $isOrg ? "/orgs/{$owner->slug}/credits" : '/profile';

        // Coupons on top-ups are priced locally (owner 2026-11-26): no Stripe coupon.
        $coupon = null;
        $discount = 0;
        if (($couponCode = trim((string) $couponCode)) !== '') {
            $coupon = app(CouponService::class)->forCredits($couponCode, (int) $pack['credits'], $owner);
            $discount = $coupon->discountOn((int) $pack['amount_minor']);
        }
        $toPay = (int) $pack['amount_minor'] - $discount;

        // Nothing (or less than Stripe's minimum) left to pay: grant now, no Checkout.
        if ($coupon && $toPay < $this->minChargeMinor()) {
            $reference = 'coupon:'.Str::uuid();
            $this->credits->addPurchased($owner, (int) $pack['credits'], 'topup', $reference, [
                'user_id' => $actor->id, 'amount_minor' => 0, 'currency' => $this->settings->currency(),
                'coupon_id' => $coupon->id, 'coupon_code' => $coupon->code, 'discount_minor' => (int) $pack['amount_minor'],
            ]);
            app(CouponService::class)->record($coupon, $owner, 'topup', [
                'reference' => $reference, 'applied_by' => $actor->id, 'discount_cents' => (int) $pack['amount_minor'],
            ]);

            return $this->url($return).'?topup=success&free=1';
        }

        $this->billing->assertAvailable();
        $metadata = [
            'kind' => self::KIND,
            'owner_type' => $isOrg ? 'organization' : 'user',
            'owner_id' => $owner->id,
            'credits' => (string) $pack['credits'],
            'amount_minor' => (string) $toPay,
            'initiated_by_user_id' => $actor->id,
            ...($coupon ? ['coupon_id' => $coupon->id, 'coupon_code' => $coupon->code, 'discount_minor' => (string) $discount] : []),
        ];
        $name = number_format($pack['credits']).' credits';
        $currency = $this->settings->currency();
        // The receipt shows the code and the original price.
        $description = $coupon
            ? "Code {$coupon->code}: ".strtoupper($currency).' '.number_format($pack['amount_minor'] / 100, 2).' − '.number_format($discount / 100, 2)
            : null;
        // VAT (Admin → Tax): the Tax Rate on the line, the platform's TRN on the receipt invoice.
        // Tax never changes the credits: the webhook grants the pack's credits from metadata.
        $vat = app(Vat::class);
        $taxRates = $vat->taxRateIds();
        $accountTaxIds = $vat->accountTaxIds();

        $session = $this->stripe->createCheckoutSession([
            'mode' => 'payment',
            'customer' => $this->billing->ensureCustomer($owner),
            'line_items' => [[
                'quantity' => 1,
                ...($taxRates ? ['tax_rates' => $taxRates] : []),
                'price_data' => [
                    'currency' => $this->settings->currency(),
                    'unit_amount' => $toPay,
                    'product_data' => array_filter([
                        'name' => $name.($isOrg ? " for {$owner->name}" : '').($coupon ? " (code {$coupon->code})" : ''),
                        'description' => $description,
                    ]),
                ],
            ]],
            'success_url' => $this->url($return).'?topup=success&session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => $this->url($return).'?topup=canceled',
            'client_reference_id' => $owner->id,
            'metadata' => $metadata,
            'payment_intent_data' => ['metadata' => $metadata],
            ...($accountTaxIds ? ['invoice_creation' => ['enabled' => true, 'invoice_data' => ['account_tax_ids' => $accountTaxIds, 'metadata' => $metadata]]] : []),
        ]);

        return $session->url;
    }

    public static function isTopUp(Session|array $session): bool
    {
        $arr = $session instanceof Session ? $session->toArray() : $session;

        return ($arr['metadata']['kind'] ?? null) === self::KIND;
    }

    /**
     * Credit a paid top-up session (webhook or return page). Returns the state for the UI.
     *
     * @return array{status: string, paid: bool, credited: bool, credits: int}
     */
    public function apply(Session $session): array
    {
        $arr = $session->toArray();
        $m = $arr['metadata'] ?? [];
        $paid = ($arr['status'] ?? null) === 'complete' && ($arr['payment_status'] ?? null) === 'paid';
        $credits = (int) ($m['credits'] ?? 0);
        $owner = match ($m['owner_type'] ?? null) {
            'organization' => Organization::find($m['owner_id'] ?? null),
            'user' => User::find($m['owner_id'] ?? null),
            default => null,
        };
        $credited = false;
        if ($paid && $owner && $credits > 0) {
            $this->credits->addPurchased($owner, $credits, 'topup', $arr['id'], [
                'user_id' => $m['initiated_by_user_id'] ?? null,
                'amount_minor' => (int) ($m['amount_minor'] ?? 0),
                'currency' => $arr['currency'] ?? $this->settings->currency(),
            ]);
            $credited = true;
        }
        // A code used at Checkout: one redemption per session (webhook and return page are idempotent).
        if ($paid && $owner && ($coupon = Coupon::find($m['coupon_id'] ?? null))) {
            app(CouponService::class)->record($coupon, $owner, 'topup', [
                'reference' => $arr['id'], 'applied_by' => $m['initiated_by_user_id'] ?? null,
                'discount_cents' => (int) ($m['discount_minor'] ?? 0) ?: null,
            ]);
        }

        return ['status' => (string) ($arr['status'] ?? 'open'), 'paid' => $paid, 'credited' => $credited, 'credits' => $credits];
    }

    public function retrieve(string $id): Session
    {
        $this->billing->assertAvailable();

        return $this->stripe->retrieveCheckoutSession($id);
    }

    private function url(string $path): string
    {
        return rtrim((string) config('app.frontend_url'), '/').$path;
    }
}
