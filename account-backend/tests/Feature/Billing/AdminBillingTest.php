<?php

namespace Tests\Feature\Billing;

use App\Models\User;
use App\Services\Billing\BillingService;
use Laravel\Sanctum\Sanctum;
use Tests\Fakes\FakeStripeGateway;

/**
 * Admin → user/org detail: billing summary, invoices, plan change, cancel.
 */
class AdminBillingTest extends BillingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));
    }

    private function paidOrg(int $seats = 3): array
    {
        $owner = User::factory()->create();
        $org = $this->orgWith($owner);
        $org->forceFill(['stripe_customer_id' => 'cus_org'])->save();
        $this->stripe->storePrice('price_team_pro', 'prod_team', 4900, 'usd', 'month', 3);
        $this->stripe->putSubscription(FakeStripeGateway::subscriptionPayload('sub_org', 'price_team_pro', 'active', $this->metadataFor($org, $this->teamPro, $owner), now()->addMonth()->getTimestamp(), false, $seats));
        app(BillingService::class)->syncSubscription($this->stripe->retrieveSubscription('sub_org'));

        return [$org, $owner];
    }

    public function test_billing_summary_and_invoices_with_stripe_links(): void
    {
        [$org] = $this->paidOrg();
        $this->stripe->customerInvoices['cus_org'] = [
            ['id' => 'in_1', 'number' => 'A-1', 'created' => 1795000000, 'total' => 14700, 'currency' => 'usd', 'status' => 'paid', 'hosted_invoice_url' => 'https://invoice.stripe.com/i/1', 'invoice_pdf' => null],
        ];

        $this->getJson("/api/admin/orgs/{$org->id}/billing")->assertOk()
            ->assertJsonPath('subscriptions.0.plan.slug', 'team-pro')
            ->assertJsonPath('subscriptions.0.quantity', 3)
            ->assertJsonPath('subscriptions.0.product.slug', 're-intel')
            ->assertJsonPath('stripe_customer_url', 'https://dashboard.stripe.com/test/customers/cus_org');

        $this->getJson("/api/admin/orgs/{$org->id}/invoices")->assertOk()
            ->assertJsonPath('invoices.0.number', 'A-1')
            ->assertJsonPath('invoices.0.hosted_invoice_url', 'https://invoice.stripe.com/i/1');

        // No Stripe customer: no invoices, no link.
        $user = User::factory()->create();
        $this->getJson("/api/admin/users/{$user->id}/invoices")->assertOk()->assertJsonPath('invoices', [])->assertJsonPath('stripe_customer_url', null);
    }

    public function test_cancel_at_period_end_and_now(): void
    {
        [$org] = $this->paidOrg();

        $this->postJson("/api/admin/orgs/{$org->id}/subscription/cancel", ['product_id' => $this->product->id, 'when' => 'period_end', 'reason' => 'asked by owner'])
            ->assertOk()->assertJsonPath('subscription.cancel_at_period_end', true);
        $this->assertSame([['sub_org', true]], $this->stripe->callsTo('setCancelAtPeriodEnd'));

        $this->postJson("/api/admin/orgs/{$org->id}/subscription/cancel", ['product_id' => $this->product->id, 'when' => 'now'])
            ->assertOk()->assertJsonPath('subscription.plan_id', $this->teamFree->id); // falls back to the free org plan
        $this->assertSame([['sub_org']], $this->stripe->callsTo('cancelNow'));
    }

    public function test_org_cancel_ends_only_that_products_item_when_it_has_others(): void
    {
        [$org, $owner] = $this->paidOrg();
        $other = \App\Models\Product::factory()->create(['slug' => 'roleplay']);
        $otherPlan = \App\Models\Plan::factory()->for($other)->organization()->paid(2000, 'price_rp')->create(['billing_period' => 'quarter']);
        $this->stripe->storePrice('price_rp', 'prod_rp', 2000, 'usd', 'month', 3);
        $payload = $this->stripe->subscriptions['sub_org'];
        $payload['items']['data'][] = ['id' => 'si_rp', 'object' => 'subscription_item', 'price' => ['id' => 'price_rp', 'object' => 'price'], 'quantity' => 2, 'metadata' => [], 'current_period_end' => $payload['items']['data'][0]['current_period_end']];
        $this->stripe->putSubscription($payload);
        app(BillingService::class)->syncSubscription($this->stripe->retrieveSubscription('sub_org'));
        $this->assertNotNull($org->subscriptionFor($other)?->stripe_subscription_item_id);

        // At period end: only the roleplay item is removed (no refund), the row stays until the period end.
        $this->postJson("/api/admin/orgs/{$org->id}/subscription/cancel", ['product_id' => $other->id, 'when' => 'period_end'])
            ->assertOk()->assertJsonPath('subscription.cancel_at_period_end', true)->assertJsonPath('subscription.plan_id', $otherPlan->id);
        $this->assertSame([['sub_org', 'si_rp', ['proration_behavior' => 'none']]], $this->stripe->callsTo('deleteSubscriptionItem'));
        $this->assertSame([], $this->stripe->callsTo('setCancelAtPeriodEnd'));
        $this->assertSame([], $this->stripe->callsTo('cancelNow'));
        $this->assertSame('active', $org->subscriptionFor($this->product)->status);

        // The last product now: the whole subscription.
        $this->postJson("/api/admin/orgs/{$org->id}/subscription/cancel", ['product_id' => $this->product->id, 'when' => 'now'])->assertOk();
        $this->assertSame([['sub_org']], $this->stripe->callsTo('cancelNow'));
    }

    public function test_personal_cancel_now_leaves_no_plan_when_free_personal_is_inactive(): void
    {
        $this->personalFree->update(['is_active' => false]);
        $user = User::factory()->create();
        $this->subscribePaid($user, $this->personalPro, 'sub_p');

        $this->postJson("/api/admin/users/{$user->id}/subscription/cancel", ['product_id' => $this->product->id, 'when' => 'now', 'reason' => 'refund case'])
            ->assertOk()->assertJsonPath('subscription.status', 'canceled')->assertJsonPath('subscription.plan_id', $this->personalPro->id);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'subscription.cancel', 'target_id' => $user->id, 'reason' => 'refund case']);
        // Recorded once (not again by the admin.audit middleware).
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('admin_audit_logs')->where('target_id', $user->id)->count());
    }

    public function test_change_plan_paid_goes_through_billing_and_unpaid_is_complimentary(): void
    {
        [$org] = $this->paidOrg(3);
        $this->putJson("/api/admin/orgs/{$org->id}/subscription", ['plan_id' => $this->teamPro->id, 'quantity' => 5])
            ->assertOk()->assertJsonPath('result', 'changed')->assertJsonPath('subscription.quantity', 5);
        $this->assertNotEmpty($this->stripe->callsTo('updateSubscriptionItem'));

        // A user with no paid plan gets Pro as complimentary (no Stripe).
        $user = User::factory()->create();
        $this->putJson("/api/admin/users/{$user->id}/subscription", ['plan_id' => $this->personalPro->id, 'reason' => 'partner'])
            ->assertOk()->assertJsonPath('subscription.plan_id', $this->personalPro->id)->assertJsonPath('subscription.is_paid', false);
        $this->assertSame([], $this->stripe->callsTo('createCheckoutSession'));

        // An org plan can't be given to a user.
        $this->putJson("/api/admin/users/{$user->id}/subscription", ['plan_id' => $this->teamPro->id])->assertNotFound();

        // Complimentary: cancel now only.
        $this->postJson("/api/admin/users/{$user->id}/subscription/cancel", ['product_id' => $this->product->id, 'when' => 'period_end'])->assertStatus(422);
        $this->postJson("/api/admin/users/{$user->id}/subscription/cancel", ['product_id' => $this->product->id, 'when' => 'now'])
            ->assertOk()->assertJsonPath('subscription.status', 'canceled');
    }

    public function test_non_admins_are_refused(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->getJson("/api/admin/users/{$user->id}/billing")->assertForbidden();
    }
}
