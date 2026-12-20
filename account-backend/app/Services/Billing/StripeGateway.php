<?php

namespace App\Services\Billing;

use Stripe\Checkout\Session;
use Stripe\Event;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Invoice;
use Stripe\Price;
use Stripe\Subscription;
use Stripe\Subscription as StripeSubscription;

/**
 * The only door to the Stripe API. Production binds StripeSdkGateway;
 * tests bind Tests\Fakes\FakeStripeGateway so no network call is made.
 *
 * Implementations throw App\Exceptions\BillingException::unavailable() when
 * Stripe isn't configured, and let \Stripe\Exception\ApiErrorException
 * bubble up (rendered as 502 / 402 in bootstrap/app.php).
 */
interface StripeGateway
{
    /**
     * @param  array<string, mixed>  $params
     * @return string The Stripe customer ID (cus_…)
     */
    public function createCustomer(array $params, string $idempotencyKey): string;

    /**
     * @param  array<string, mixed>  $params
     */
    public function createCheckoutSession(array $params): Session;

    /**
     * Retrieved with `subscription` expanded.
     */
    public function retrieveCheckoutSession(string $id): Session;

    /**
     * @return string The portal URL
     */
    public function createPortalSession(string $customerId, string $returnUrl): string;

    public function retrieveSubscription(string $id): StripeSubscription;

    /**
     * Swap the first item's price (proration_behavior=always_invoice,
     * payment_behavior=pending_if_incomplete) and clear any scheduled
     * cancellation.
     */
    public function swapSubscriptionPrice(StripeSubscription $subscription, string $priceId): StripeSubscription;

    public function setCancelAtPeriodEnd(string $id, bool $flag): StripeSubscription;

    /**
     * Add an item (one product of an org subscription) and return the
     * refreshed subscription. $params: price, quantity, proration_behavior,
     * proration_date?, payment_behavior?, metadata?
     *
     * @param  array<string, mixed>  $params
     */
    public function addSubscriptionItem(string $subscriptionId, array $params): StripeSubscription;

    /**
     * Update one item (quantity, price, metadata, proration_behavior,
     * proration_date, payment_behavior) and return the refreshed subscription.
     *
     * @param  array<string, mixed>  $params
     */
    public function updateSubscriptionItem(string $subscriptionId, string $itemId, array $params): StripeSubscription;

    /**
     * Remove one item (e.g. proration_behavior=none) and return the refreshed subscription.
     *
     * @param  array<string, mixed>  $params
     */
    public function deleteSubscriptionItem(string $subscriptionId, string $itemId, array $params): StripeSubscription;

    /**
     * Invoice preview (invoices.createPreview): with
     * subscription_details.proration_behavior=always_invoice it is the
     * proration invoice a change would charge right now.
     *
     * @param  array<string, mixed>  $params
     */
    public function previewInvoice(array $params): Invoice;

    public function cancelNow(string $id): void;

    /** Retrieved with `tiers` expanded (tiered Prices). */
    /**
     * A customer's latest invoices (newest first), for Admin.
     *
     * @return array<int, array{id: string, number: ?string, created: int, total: int, currency: string, status: ?string, hosted_invoice_url: ?string, invoice_pdf: ?string}>
     */
    public function listInvoices(string $customerId, int $limit = 24): array;

    public function retrievePrice(string $id): Price;

    /**
     * Create a Product and a recurring Price for it ($unitLabel "seat" for
     * org plans). $amount: an int = per-unit Price; seat bands
     * (App\Support\SeatPricing shape) = graduated tiered Price.
     *
     * @param  array<string, string>  $metadata
     * @param  int|array<int, array<string, mixed>>  $amount
     */
    public function createProductAndPrice(string $name, array $metadata, int|array $amount, string $currency, string $interval, int $intervalCount = 1, ?string $unitLabel = null): Price;

    /**
     * Create a recurring Price on an existing Product ($amount as above).
     *
     * @param  array<string, string>  $metadata
     * @param  int|array<int, array<string, mixed>>  $amount
     */
    public function createPrice(string $productId, array $metadata, int|array $amount, string $currency, string $interval, int $intervalCount = 1): Price;

    /**
     * Update a Product (e.g. `name`, `default_price`).
     *
     * @param  array<string, mixed>  $params
     */
    public function updateProduct(string $productId, array $params): void;

    /**
     * Archive a Price (`active=false`): no new checkouts, existing
     * subscriptions keep billing on it.
     */
    public function deactivatePrice(string $priceId): void;

    /**
     * Create a manual Tax Rate (display_name, percentage, inclusive, country, …); returns its id.
     * Percentage and inclusive can't be changed later, so a change means a new Tax Rate.
     *
     * @param  array<string, mixed>  $params
     */
    public function createTaxRate(array $params): string;

    public function deactivateTaxRate(string $id): void;

    /**
     * Coupons (App\Services\Coupons\CouponSync). A Coupon's discount can't be edited
     * (only name/metadata), a Promotion code's only `active`/metadata.
     *
     * @param  array<string, mixed>  $params
     */
    public function createCoupon(array $params): string;

    /** @param  array<string, mixed>  $params  name / metadata */
    public function updateCoupon(string $id, array $params): void;

    /** Existing customers keep a deleted Coupon's discount. */
    public function deleteCoupon(string $id): void;

    /** @param  array<string, mixed>  $params */
    public function createPromotionCode(array $params): string;

    /** @param  array<string, mixed>  $params  active / metadata */
    public function updatePromotionCode(string $id, array $params): void;

    /** Put a Coupon on an existing subscription (future invoices). */
    public function applySubscriptionCoupon(string $subscriptionId, string $couponId): Subscription;

    /** The platform's own tax ID (e.g. ae_trn), shown on invoices; returns its id. */
    public function createAccountTaxId(string $type, string $value): string;

    public function deleteTaxId(string $id): void;

    /**
     * Verify the Stripe-Signature header and build the event.
     *
     * @throws SignatureVerificationException
     * @throws \UnexpectedValueException
     */
    public function constructEvent(string $payload, string $sigHeader): Event;
}
