<?php

namespace Tests\Feature\Billing;

use App\Models\Plan;
use App\Models\User;
use App\Services\Billing\BillingService;
use App\Services\Billing\Vat;
use Laravel\Sanctum\Sanctum;
use Tests\Fakes\FakeStripeGateway;

/**
 * VAT via Stripe manual Tax Rates (App\Services\Billing\Vat).
 */
class VatTest extends BillingTestCase
{
    private const BANDS = [
        ['up_to' => 2, 'flat_cents' => 100000],
        ['up_to' => 3, 'unit_cents' => 20000],
        ['up_to' => 4, 'unit_cents' => 5000],
        ['up_to' => null, 'unit_cents' => 4000],
    ];

    private function admin(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));
    }

    public function test_admin_enables_vat_and_it_syncs_a_tax_rate_and_the_trn(): void
    {
        $this->admin();

        $this->putJson('/api/admin/billing/tax', [
            'vat_enabled' => true, 'vat_rate' => 5, 'vat_inclusive' => false, 'vat_label' => 'VAT', 'vat_trn' => '100-1234-5670-0003',
        ])->assertOk()
            ->assertJsonPath('vat.enabled', true)
            ->assertJsonPath('vat.trn', '100123456700003')
            ->assertJsonPath('stripe.tax_rate_id', 'txr_fake_1');

        [$params] = $this->stripe->callsTo('createTaxRate')[0];
        $this->assertSame(['display_name' => 'VAT', 'percentage' => 5.0, 'inclusive' => false, 'country' => 'AE', 'jurisdiction' => 'AE', 'tax_type' => 'vat'], $params);
        $this->assertSame([['ae_trn', '100123456700003']], $this->stripe->callsTo('createAccountTaxId'));

        // Same values again: nothing new in Stripe.
        $this->putJson('/api/admin/billing/tax', ['vat_rate' => 5])->assertOk();
        $this->assertCount(1, $this->stripe->callsTo('createTaxRate'));

        // A new rate: a new Tax Rate, the old one archived; the TRN is kept.
        $this->putJson('/api/admin/billing/tax', ['vat_rate' => 7.5])->assertOk()->assertJsonPath('stripe.tax_rate_id', 'txr_fake_3');
        $this->assertSame([['txr_fake_1']], $this->stripe->callsTo('deactivateTaxRate'));
        $this->assertCount(1, $this->stripe->callsTo('createAccountTaxId'));
    }

    public function test_vat_settings_are_validated(): void
    {
        $this->admin();

        $this->putJson('/api/admin/billing/tax', ['vat_rate' => 0])->assertStatus(422)->assertJsonValidationErrors('vat_rate');
        $this->putJson('/api/admin/billing/tax', ['vat_country' => 'UAE'])->assertStatus(422)->assertJsonValidationErrors('vat_country');
        $this->putJson('/api/admin/billing/tax', ['vat_label' => ''])->assertStatus(422)->assertJsonValidationErrors('vat_label');
    }

    public function test_checkout_carries_the_tax_rate_and_trn_and_previews_include_vat(): void
    {
        $this->admin();
        $this->putJson('/api/admin/billing/tax', ['vat_enabled' => true, 'vat_rate' => 5, 'vat_trn' => '100123456700003'])->assertOk();

        $owner = User::factory()->create();
        $org = $this->orgWith($owner);
        Sanctum::actingAs($owner);
        $plan = Plan::factory()->for($this->product)->organization()
            ->create(['billing_period' => 'year', 'price_bands' => self::BANDS, 'stripe_price_id' => 'price_bands', 'stripe_product_id' => 'prod_b']);
        $this->stripe->storePrice('price_bands', 'prod_b', self::BANDS, 'usd', 'year');
        $this->subscribe($org, $this->teamFree, null, ['quantity' => 2]);
        $url = "/api/orgs/{$org->slug}/subscription";

        $this->postJson("{$url}/preview", ['plan_id' => $plan->id, 'quantity' => 5])
            ->assertOk()
            ->assertJsonPath('preview.recurring_amount_cents', 129000)
            ->assertJsonPath('preview.tax_now_cents', 6450)
            ->assertJsonPath('preview.amount_due_now_cents', 135450)
            ->assertJsonPath('preview.vat.label', 'VAT')
            ->assertJsonPath('preview.vat.inclusive', false)
            ->assertJsonPath('preview.plan.vat.rate', 5);

        $this->putJson($url, ['plan_id' => $plan->id, 'quantity' => 5])->assertOk();
        [$session] = $this->stripe->callsTo('createCheckoutSession')[0];
        $this->assertSame(['txr_fake_1'], $session['subscription_data']['default_tax_rates']);
        $this->assertSame(['account_tax_ids' => ['txi_fake_2']], $session['subscription_data']['invoice_settings']);

        // Paying for 5; add a 6th with half the year left: (1,330 − 1,290) × ½ = 20 + 5% VAT.
        $org->forceFill(['stripe_customer_id' => 'cus_org'])->save();
        $payload = FakeStripeGateway::subscriptionPayload('sub_org', 'price_bands', 'active', $this->metadataFor($org, $plan, $owner), now()->addMonths(6)->getTimestamp(), false, 5);
        $payload['default_tax_rates'] = ['txr_fake_1'];
        $this->stripe->putSubscription($payload);
        app(BillingService::class)->syncSubscription($this->stripe->retrieveSubscription('sub_org'));

        $this->postJson("{$url}/preview", ['plan_id' => $plan->id, 'quantity' => 6])
            ->assertOk()
            ->assertJsonPath('preview.action', 'add_seats')
            ->assertJsonPath('preview.amount_due_now_cents', 2100)
            ->assertJsonPath('preview.tax_now_cents', 100);
    }

    public function test_off_by_default_and_inclusive_maths(): void
    {
        $vat = app(Vat::class);
        $this->assertNull($vat->present());
        $this->assertSame(['subtotal_cents' => 1000, 'tax_cents' => 0, 'total_cents' => 1000], $vat->on(1000));
        $this->assertSame([], $vat->taxRateIds());

        $this->admin();
        $this->putJson('/api/admin/billing/tax', ['vat_enabled' => true, 'vat_rate' => 5, 'vat_inclusive' => true])->assertOk();

        $vat = app(Vat::class);
        $this->assertSame(['subtotal_cents' => 105000, 'tax_cents' => 5000, 'total_cents' => 105000], $vat->on(105000));
        $this->getJson('/api/plans?product=re-intel&scope=organization')->assertOk()->assertJsonPath('plans.0.vat.inclusive', true);

        // Without Stripe, nothing is pushed and checkouts carry no tax rate.
        config(['services.stripe.secret' => '']);
        $this->assertSame([], app(Vat::class)->taxRateIds());
    }
}
