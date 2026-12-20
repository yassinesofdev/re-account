<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\User;
use App\Services\AdminAudit;
use App\Services\Billing\BillingService;
use App\Services\Billing\OrgBillingService;
use App\Services\Billing\StripeGateway;
use App\Services\SubscriptionService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Admin → user/org detail: subscriptions (plan change, cancel) and Stripe invoices
 * (.project/plans/admin-accounts.md). Reuses the billing services; the only admin
 * extra is a complimentary plan (no Stripe) when the account isn't paying.
 */
class AdminBillingController extends Controller
{
    public function __construct(
        private readonly BillingService $billing,
        private readonly StripeGateway $stripe,
        private readonly SubscriptionService $subscriptions,
    ) {}

    public function userBilling(User $user)
    {
        return response()->json($this->billingFor($user));
    }

    public function orgBilling(Organization $org)
    {
        return response()->json($this->billingFor($org));
    }

    public function userInvoices(User $user)
    {
        return response()->json($this->invoicesFor($user));
    }

    public function orgInvoices(Organization $org)
    {
        return response()->json($this->invoicesFor($org));
    }

    public function userChange(Request $request, User $user)
    {
        return $this->change($request, $user);
    }

    public function orgChange(Request $request, Organization $org)
    {
        return $this->change($request, $org);
    }

    public function userCancel(Request $request, User $user)
    {
        return $this->cancel($request, $user);
    }

    public function orgCancel(Request $request, Organization $org)
    {
        return $this->cancel($request, $org);
    }

    /** @return array<string, mixed> */
    private function billingFor(User|Organization $subject): array
    {
        $scope = $subject instanceof Organization ? 'organization' : 'personal';

        return [
            'subscriptions' => $subject->subscriptions()->with('plan', 'product')->get()
                ->map(fn (Subscription $s) => [...$this->billing->present($s), 'product' => $s->product?->only(['id', 'name', 'slug'])])
                ->values(),
            // Plans an admin can move this account to, per product.
            'plans' => Plan::where('scope', $scope)->where('is_active', true)->orderBy('price_cents')->get(),
            'products' => Product::where('is_active', true)->where('super_admin_only', false)->orderBy('name')->get(['id', 'name', 'slug']),
            'stripe_customer_id' => $subject->stripe_customer_id,
            'stripe_customer_url' => $this->customerUrl($subject->stripe_customer_id),
        ];
    }

    /** @return array<string, mixed> */
    private function invoicesFor(User|Organization $subject): array
    {
        $invoices = [];
        $available = $this->billing->isAvailable();

        if ($available && $subject->stripe_customer_id) {
            $invoices = $this->stripe->listInvoices($subject->stripe_customer_id);
        }

        return [
            'invoices' => $invoices,
            'stripe_configured' => $available,
            'stripe_customer_url' => $this->customerUrl($subject->stripe_customer_id),
        ];
    }

    /**
     * PUT {product_id?, plan_id, quantity?, reason?}: paying accounts go through the normal
     * billing services (prorations as for the customer); others get the plan as complimentary.
     */
    private function change(Request $request, User|Organization $subject)
    {
        $isOrg = $subject instanceof Organization;
        $data = $request->validate([
            'plan_id' => ['required', 'uuid'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $plan = Plan::where('id', $data['plan_id'])->where('scope', $isOrg ? 'organization' : 'personal')->firstOrFail();
        $current = $subject->subscriptionFor($plan->product);
        $before = $current?->only(['plan_id', 'quantity', 'status', 'cancel_at_period_end']);

        if ($current?->is_paid) {
            $outcome = $isOrg
                ? app(OrgBillingService::class)->changePlan($subject, $plan, $request->user(), $data['quantity'] ?? null)
                : $this->billing->changePlan($subject, $plan, $request->user());
            if ($outcome['result'] === 'checkout') {
                throw ValidationException::withMessages(['plan_id' => 'This change needs the customer to pay at checkout.']);
            }
            $row = $outcome['subscription'];
            $result = $outcome['result'];
        } else {
            // Not paying: assign as complimentary (no Stripe). Org quantity: given, current or the plan's minimum.
            $quantity = $isOrg ? max($plan->minSeats(), (int) ($data['quantity'] ?? $current?->quantity ?? $plan->minSeats())) : null;
            $row = $this->subscriptions->switchPlan($subject, $plan, $quantity);
            $result = 'changed';
        }

        $this->audit($request, 'subscription.change', $subject, $before, $row?->fresh()?->only(['plan_id', 'quantity', 'status', 'cancel_at_period_end']), $data['reason'] ?? null);

        return response()->json(['result' => $result, 'subscription' => $this->billing->present($row?->fresh())]);
    }

    /** POST {product_id, when: period_end|now, reason?}. */
    private function cancel(Request $request, User|Organization $subject)
    {
        $data = $request->validate([
            'product_id' => ['required', 'uuid', 'exists:products,id'],
            'when' => ['required', Rule::in(['period_end', 'now'])],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $row = $subject->subscriptionFor(Product::findOrFail($data['product_id']));
        if (! $row) {
            throw ValidationException::withMessages(['product_id' => 'There is no subscription for this product.']);
        }
        $before = $row->only(['plan_id', 'quantity', 'status', 'cancel_at_period_end']);

        if ($row->is_paid && $subject instanceof Organization) {
            // Only this product's item; the whole subscription only when it's the org's last product.
            app(OrgBillingService::class)->endProduct($row, $data['when'] === 'now');
        } elseif ($row->is_paid) {
            $this->billing->assertAvailable();
            $updated = $data['when'] === 'now'
                ? (function () use ($row) {
                    $this->stripe->cancelNow($row->stripe_subscription_id);

                    return $this->stripe->retrieveSubscription($row->stripe_subscription_id);
                })()
                : $this->stripe->setCancelAtPeriodEnd($row->stripe_subscription_id, true);
            // Ended personal plans have no free fallback (free personal plans are inactive): status canceled.
            $this->billing->syncSubscription($updated);
        } else {
            if ($data['when'] === 'period_end') {
                throw ValidationException::withMessages(['when' => 'This plan isn\'t billed, so it can only end now.']);
            }
            $row->forceFill(['status' => 'canceled', 'canceled_at' => now()])->save();
        }

        $row->refresh();
        $this->audit($request, 'subscription.cancel', $subject, $before, [...$row->only(['plan_id', 'quantity', 'status', 'cancel_at_period_end']), 'when' => $data['when']], $data['reason'] ?? null);

        return response()->json(['subscription' => $this->billing->present($row)]);
    }

    private function customerUrl(?string $customerId): ?string
    {
        if (! $customerId) {
            return null;
        }
        $test = str_starts_with((string) config('services.stripe.secret'), 'sk_test_') || str_starts_with((string) config('services.stripe.secret'), 'rk_test_');

        return 'https://dashboard.stripe.com/'.($test ? 'test/' : '')."customers/{$customerId}";
    }

    /**
     * Admin audit log (App\Services\AdminAudit: actor, IP and user agent come from the request).
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function audit(Request $request, string $action, User|Organization $target, ?array $before, ?array $after, ?string $reason): void
    {
        app(AdminAudit::class)->record($action, $target, before: $before, after: $after, reason: $reason);
        // Self-audited: the admin.audit middleware must not log this write again.
        $request->attributes->set('audited', true);
    }
}
