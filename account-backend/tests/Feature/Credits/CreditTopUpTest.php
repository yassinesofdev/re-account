<?php

namespace Tests\Feature\Credits;

use App\Models\CreditLot;
use App\Models\CreditWallet;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Billing\BillingTestCase;

/** Credit top-ups: Stripe Checkout (mode=payment) through the fake gateway. */
class CreditTopUpTest extends BillingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-15 10:00:00');
        app(Settings::class)->update([
            'credit_price' => 1, 'credits_per_price' => 100, 'currency' => 'usd',
            'credit_packs' => [['credits' => 1000, 'discount_percent' => 0], ['credits' => 5000, 'discount_percent' => 10]],
            'meters' => ['ai.answer' => ['label' => 'AI', 'product' => 're-intel', 'prices' => ['output_tokens' => 50]]],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pay(string $id): void
    {
        $this->stripe->sessions[$id]['status'] = 'complete';
        $this->stripe->sessions[$id]['payment_status'] = 'paid';
    }

    public function test_packs_are_priced_from_the_credit_price_with_discount(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/credits/packs')->assertOk()->assertExactJson([
            'currency' => 'usd', 'stripe_configured' => true, 'vat' => null,
            'packs' => [
                ['index' => 0, 'credits' => 1000, 'discount_percent' => 0, 'amount_minor' => 1000, 'full_amount_minor' => 1000],
                ['index' => 1, 'credits' => 5000, 'discount_percent' => 10, 'amount_minor' => 4500, 'full_amount_minor' => 5000],
            ],
        ]);
    }

    public function test_solo_top_up_via_checkout_and_webhook_credits_purchased_once(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $url = $this->postJson('/api/profile/credits/checkout', ['pack' => 1])->assertOk()->json('checkout_url');
        $this->assertStringContainsString('checkout.stripe.com', $url);

        $params = $this->stripe->callsTo('createCheckoutSession')[0][0];
        $this->assertSame('payment', $params['mode']);
        $this->assertSame(4500, $params['line_items'][0]['price_data']['unit_amount']);
        $this->assertSame('usd', $params['line_items'][0]['price_data']['currency']);
        $this->assertSame('credit_topup', $params['metadata']['kind']);
        $this->assertStringContainsString('/profile?topup=success', $params['success_url']);
        $id = array_key_last($this->stripe->sessions);

        // Not paid yet: nothing credited.
        $this->postWebhook('checkout.session.completed', ['id' => $id], 'evt_open')->assertOk();
        $this->assertSame(0, CreditLot::count());

        $this->pay($id);
        $this->postWebhook('checkout.session.completed', ['id' => $id], 'evt_paid')->assertOk();
        $this->postWebhook('checkout.session.completed', ['id' => $id], 'evt_paid_again')->assertOk();
        $this->getJson("/api/credits/checkout-sessions/{$id}")->assertOk()->assertJson(['paid' => true, 'credits' => 5000]);

        $wallet = CreditWallet::where('kind', 'personal')->where('user_id', $user->id)->sole();
        $this->assertEquals(5000, $wallet->purchased_balance);
        $this->assertSame(1, CreditLot::count());
        $this->getJson('/api/profile/credits')->assertJson(['balance' => 5000, 'history' => [['type' => 'topup', 'amount' => 5000]]]);
    }

    public function test_purchased_lot_gets_the_expiry_setting_and_spending_uses_it(): void
    {
        app(Settings::class)->update(['purchased_credits_expiry_months' => 12]);
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->postJson('/api/profile/credits/checkout', ['pack' => 0])->assertOk();
        $id = array_key_last($this->stripe->sessions);
        $this->pay($id);
        $this->getJson("/api/credits/checkout-sessions/{$id}")->assertOk()->assertJson(['credited' => true]);

        $lot = CreditLot::sole();
        $this->assertSame('2027-11-15', $lot->expires_at->toDateString());

        $this->postJson('/api/product/credits/usage', ['product' => 're-intel', 'user_id' => $user->id, 'meter' => 'ai.answer', 'usage' => ['output_tokens' => 2000], 'idempotency_key' => 'u1'], ['X-Product-Secret' => 'product-secret', 'Accept' => 'application/json'])
            ->assertCreated()->assertJson(['charged' => 10, 'balance' => 990]);
        $this->assertEquals(990, $lot->fresh()->remaining);
    }

    public function test_org_owners_and_admins_top_up_the_pool_members_cannot(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $org = $this->orgWith($owner, ['member' => $member]);

        Sanctum::actingAs($member);
        $this->postJson("/api/orgs/{$org->slug}/credits/checkout", ['pack' => 0])->assertForbidden();

        Sanctum::actingAs($owner);
        $this->postJson("/api/orgs/{$org->slug}/credits/checkout", ['pack' => 0])->assertOk();
        $id = array_key_last($this->stripe->sessions);
        $this->assertStringContainsString("/orgs/{$org->slug}/credits?topup=success", $this->stripe->callsTo('createCheckoutSession')[0][0]['success_url']);
        $this->pay($id);
        $this->postWebhook('checkout.session.completed', ['id' => $id])->assertOk();

        $this->assertEquals(1000, CreditWallet::where('kind', 'org')->where('org_id', $org->id)->sole()->purchased_balance);
        // Another user can't read someone else's session.
        Sanctum::actingAs($member);
        $this->getJson("/api/credits/checkout-sessions/{$id}")->assertNotFound();
    }

    public function test_unknown_pack_and_stripe_not_configured(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/profile/credits/checkout', ['pack' => 9])->assertStatus(422)->assertJson(['code' => 'unknown_pack']);

        config(['services.stripe.secret' => '']);
        $this->getJson('/api/credits/packs')->assertOk()->assertJson(['stripe_configured' => false]);
        $this->postJson('/api/profile/credits/checkout', ['pack' => 0])->assertStatus(503)->assertJson(['code' => 'billing_unavailable']);
    }

    private function enableVat(bool $inclusive = false, ?string $trn = '100123456700003'): void
    {
        app(Settings::class)->update(['vat_enabled' => true, 'vat_rate' => 5, 'vat_inclusive' => $inclusive, 'vat_label' => 'VAT', 'vat_trn' => $trn]);
    }

    public function test_vat_goes_on_the_top_up_line_and_invoice_but_not_the_credits(): void
    {
        $this->enableVat();
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/credits/packs')->assertOk()->assertJsonPath('vat', ['label' => 'VAT', 'rate' => 5, 'inclusive' => false]);

        $this->postJson('/api/profile/credits/checkout', ['pack' => 0])->assertOk();
        $params = $this->stripe->callsTo('createCheckoutSession')[0][0];
        $this->assertSame(['txr_fake_1'], $params['line_items'][0]['tax_rates']);
        $this->assertSame(1000, $params['line_items'][0]['price_data']['unit_amount']); // the pack price, tax added by Stripe
        $this->assertTrue($params['invoice_creation']['enabled']);
        $this->assertSame(['txi_fake_2'], $params['invoice_creation']['invoice_data']['account_tax_ids']);

        $id = array_key_last($this->stripe->sessions);
        $this->pay($id);
        $this->postWebhook('checkout.session.completed', ['id' => $id])->assertOk();
        $this->assertEquals(1000, CreditWallet::where('kind', 'personal')->where('user_id', $user->id)->sole()->purchased_balance);
    }

    public function test_inclusive_vat_and_no_trn(): void
    {
        $this->enableVat(inclusive: true, trn: null);
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/credits/packs')->assertJsonPath('vat.inclusive', true);

        $this->postJson('/api/profile/credits/checkout', ['pack' => 0])->assertOk();
        $params = $this->stripe->callsTo('createCheckoutSession')[0][0];
        $this->assertSame(['txr_fake_1'], $params['line_items'][0]['tax_rates']);
        $this->assertArrayNotHasKey('invoice_creation', $params);
    }

    public function test_without_vat_nothing_tax_related_is_sent(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/profile/credits/checkout', ['pack' => 0])->assertOk();
        $params = $this->stripe->callsTo('createCheckoutSession')[0][0];
        $this->assertArrayNotHasKey('tax_rates', $params['line_items'][0]);
        $this->assertArrayNotHasKey('invoice_creation', $params);
        $this->assertSame([], $this->stripe->callsTo('createTaxRate'));
    }
}
