<?php

namespace App\Services\Billing;

use App\Exceptions\BillingException;
use App\Support\SeatPricing;
use Stripe\Checkout\Session;
use Stripe\Event;
use Stripe\Invoice;
use Stripe\Price;
use Stripe\StripeClient;
use Stripe\Subscription;
use Stripe\Subscription as StripeSubscription;
use Stripe\Webhook;

class StripeSdkGateway implements StripeGateway
{
    private ?StripeClient $client = null;

    public function createCustomer(array $params, string $idempotencyKey): string
    {
        return $this->client()->customers->create($params, ['idempotency_key' => $idempotencyKey])->id;
    }

    public function createCheckoutSession(array $params): Session
    {
        return $this->client()->checkout->sessions->create($params);
    }

    public function retrieveCheckoutSession(string $id): Session
    {
        return $this->client()->checkout->sessions->retrieve($id, ['expand' => ['subscription']]);
    }

    public function createPortalSession(string $customerId, string $returnUrl): string
    {
        return $this->client()->billingPortal->sessions->create([
            'customer' => $customerId,
            'return_url' => $returnUrl,
        ])->url;
    }

    public function retrieveSubscription(string $id): StripeSubscription
    {
        return $this->client()->subscriptions->retrieve($id);
    }

    public function swapSubscriptionPrice(StripeSubscription $subscription, string $priceId): StripeSubscription
    {
        return $this->client()->subscriptions->update($subscription->id, [
            'items' => [['id' => $subscription->items->data[0]->id, 'price' => $priceId]],
            'proration_behavior' => 'always_invoice',
            'payment_behavior' => 'pending_if_incomplete',
            'cancel_at_period_end' => false,
        ]);
    }

    public function setCancelAtPeriodEnd(string $id, bool $flag): StripeSubscription
    {
        return $this->client()->subscriptions->update($id, ['cancel_at_period_end' => $flag]);
    }

    public function addSubscriptionItem(string $subscriptionId, array $params): StripeSubscription
    {
        $this->client()->subscriptionItems->create(['subscription' => $subscriptionId, ...$params]);

        return $this->retrieveSubscription($subscriptionId);
    }

    public function updateSubscriptionItem(string $subscriptionId, string $itemId, array $params): StripeSubscription
    {
        $this->client()->subscriptionItems->update($itemId, $params);

        return $this->retrieveSubscription($subscriptionId);
    }

    public function deleteSubscriptionItem(string $subscriptionId, string $itemId, array $params): StripeSubscription
    {
        $this->client()->subscriptionItems->delete($itemId, $params);

        return $this->retrieveSubscription($subscriptionId);
    }

    public function previewInvoice(array $params): Invoice
    {
        return $this->client()->invoices->createPreview($params);
    }

    public function cancelNow(string $id): void
    {
        $this->client()->subscriptions->cancel($id);
    }

    public function listInvoices(string $customerId, int $limit = 24): array
    {
        $list = $this->client()->invoices->all(['customer' => $customerId, 'limit' => min(100, $limit)]);

        return array_map(fn ($i) => [
            'id' => $i->id,
            'number' => $i->number,
            'created' => (int) $i->created,
            'total' => (int) $i->total,
            'currency' => (string) $i->currency,
            'status' => $i->status,
            'hosted_invoice_url' => $i->hosted_invoice_url,
            'invoice_pdf' => $i->invoice_pdf,
        ], $list->data);
    }

    public function retrievePrice(string $id): Price
    {
        return $this->client()->prices->retrieve($id, ['expand' => ['tiers']]);
    }

    public function createProductAndPrice(string $name, array $metadata, int|array $amount, string $currency, string $interval, int $intervalCount = 1, ?string $unitLabel = null): Price
    {
        $product = $this->client()->products->create(array_filter([
            'name' => $name,
            'metadata' => $metadata,
            'unit_label' => $unitLabel,
        ]));

        return $this->createPrice($product->id, $metadata, $amount, $currency, $interval, $intervalCount);
    }

    public function createPrice(string $productId, array $metadata, int|array $amount, string $currency, string $interval, int $intervalCount = 1): Price
    {
        // Seat bands → graduated tiers (quantity = seats); an int → per_unit.
        $pricing = is_array($amount)
            ? ['billing_scheme' => 'tiered', 'tiers_mode' => 'graduated', 'tiers' => SeatPricing::toStripeTiers($amount), 'expand' => ['tiers']]
            : ['unit_amount' => $amount];

        return $this->client()->prices->create([
            'product' => $productId,
            ...$pricing,
            'currency' => $currency,
            'recurring' => ['interval' => $interval, 'interval_count' => $intervalCount],
            'metadata' => $metadata,
        ]);
    }

    public function updateProduct(string $productId, array $params): void
    {
        $this->client()->products->update($productId, $params);
    }

    public function createTaxRate(array $params): string
    {
        return $this->client()->taxRates->create($params)->id;
    }

    public function createCoupon(array $params): string
    {
        return $this->client()->coupons->create($params)->id;
    }

    public function updateCoupon(string $id, array $params): void
    {
        $this->client()->coupons->update($id, $params);
    }

    public function deleteCoupon(string $id): void
    {
        $this->client()->coupons->delete($id);
    }

    public function createPromotionCode(array $params): string
    {
        return $this->client()->promotionCodes->create($params)->id;
    }

    public function updatePromotionCode(string $id, array $params): void
    {
        $this->client()->promotionCodes->update($id, $params);
    }

    public function applySubscriptionCoupon(string $subscriptionId, string $couponId): Subscription
    {
        return $this->client()->subscriptions->update($subscriptionId, ['discounts' => [['coupon' => $couponId]]]);
    }

    public function deactivateTaxRate(string $id): void
    {
        $this->client()->taxRates->update($id, ['active' => false]);
    }

    public function createAccountTaxId(string $type, string $value): string
    {
        return $this->client()->taxIds->create(['type' => $type, 'value' => $value, 'owner' => ['type' => 'self']])->id;
    }

    public function deleteTaxId(string $id): void
    {
        $this->client()->taxIds->delete($id);
    }

    public function deactivatePrice(string $priceId): void
    {
        $this->client()->prices->update($priceId, ['active' => false]);
    }

    public function constructEvent(string $payload, string $sigHeader): Event
    {
        $secret = (string) config('services.stripe.webhook_secret');

        if ($secret === '') {
            throw BillingException::unavailable();
        }

        return Webhook::constructEvent($payload, $sigHeader, $secret);
    }

    private function client(): StripeClient
    {
        $secret = (string) config('services.stripe.secret');

        if ($secret === '') {
            throw BillingException::unavailable();
        }

        return $this->client ??= new StripeClient($secret);
    }
}
