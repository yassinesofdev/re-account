<?php

namespace Tests\Feature\Billing;

use App\Models\Coupon;
use App\Models\User;
use App\Services\Billing\BillingService;
use App\Services\Coupons\CouponService;
use App\Services\Settings;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Fakes\FakeStripeGateway;

/**
 * Coupons (owner 2026-11-26): DB master copy, Stripe Coupon + Promotion code sync,
 * codes at checkout (personal, org), admin apply, credit top-ups priced locally, labels.
 */
class CouponTest extends BillingTestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['is_super_admin' => true]);
        $this->teamPro->update(['stripe_product_id' => 'prod_team']);
    }

    private function create(array $attrs = []): array
    {
        Sanctum::actingAs($this->admin);

        return $this->postJson('/api/admin/coupons', [
            'code' => 'save20', 'name' => 'Launch 20', 'percent_off' => 20, 'duration' => 'once', ...$attrs,
        ])->assertCreated()->json('coupon');
    }

    public function test_admin_creates_and_syncs_a_coupon_then_edits_create_new_stripe_objects(): void
    {
        $c = $this->create(['scope' => 'personal']);
        $this->assertSame('SAVE20', $c['code']);
        $this->assertSame('not_synced', $c['stripe_sync_status']);
        $this->assertTrue($c['require_card']); // once → card required by default

        $synced = $this->postJson("/api/admin/coupons/{$c['id']}/stripe-sync")->assertOk()->json('coupon');
        $this->assertSame('synced', $synced['stripe_sync_status']);
        [$params] = $this->stripe->callsTo('createCoupon')[0];
        $this->assertSame(['name' => 'Launch 20', 'percent_off' => 20.0, 'duration' => 'once', 'metadata' => ['coupon_id' => $c['id']]], $params);
        [$promo] = $this->stripe->callsTo('createPromotionCode')[0];
        $this->assertSame('SAVE20', $promo['code']);

        // Name only: updated in place.
        $this->putJson("/api/admin/coupons/{$c['id']}", ['name' => 'Launch twenty'])->assertJsonPath('coupon.stripe_sync_status', 'out_of_sync');
        $this->postJson("/api/admin/coupons/{$c['id']}/stripe-sync")->assertJsonPath('coupon.stripe_sync_status', 'synced');
        $this->assertCount(1, $this->stripe->callsTo('createCoupon'));
        $this->assertSame([[$synced['stripe_coupon_id'], ['name' => 'Launch twenty']]], $this->stripe->callsTo('updateCoupon'));

        // Active off: the code's `active` in place.
        $this->putJson("/api/admin/coupons/{$c['id']}", ['is_active' => false]);
        $this->postJson("/api/admin/coupons/{$c['id']}/stripe-sync")->assertOk();
        $this->assertSame([$synced['stripe_promotion_code_id'], ['active' => false]], $this->stripe->callsTo('updatePromotionCode')[0]);

        // Discount change: a new Coupon + code; old Coupon deleted, old code deactivated.
        $this->putJson("/api/admin/coupons/{$c['id']}", ['percent_off' => 25, 'is_active' => true]);
        $new = $this->postJson("/api/admin/coupons/{$c['id']}/stripe-sync")->assertOk()->json('coupon');
        $this->assertNotSame($synced['stripe_coupon_id'], $new['stripe_coupon_id']);
        $this->assertSame([[$synced['stripe_coupon_id']]], $this->stripe->callsTo('deleteCoupon'));
        $this->assertCount(2, $this->stripe->callsTo('createPromotionCode'));
    }

    public function test_credits_only_coupon_is_not_synced_and_refused_for_plans(): void
    {
        $c = $this->create(['code' => 'CREDITS10', 'applies_to' => 'credits']);
        $this->assertSame('not_required', $c['stripe_sync_status']);
        $this->postJson("/api/admin/coupons/{$c['id']}/stripe-sync")->assertOk();
        $this->assertSame([], $this->stripe->callsTo('createCoupon'));

        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->putJson('/api/profile/subscription', ['plan_id' => $this->personalPro->id, 'coupon_code' => 'credits10'])
            ->assertStatus(422)->assertJsonPath('errors.coupon_code.0', 'This code is for credit packs only, not for plans.');
    }

    public function test_personal_checkout_with_a_code_and_redemption_on_completion(): void
    {
        $c = $this->create();
        $this->postJson("/api/admin/coupons/{$c['id']}/stripe-sync")->assertOk();
        $promo = Coupon::find($c['id'])->stripe_promotion_code_id;

        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->postJson('/api/coupons/check', ['code' => 'Save20', 'plan_id' => $this->personalPro->id])
            ->assertOk()->assertJsonPath('coupon.before_cents', 1200)->assertJsonPath('coupon.after_cents', 960);

        $this->putJson('/api/profile/subscription', ['plan_id' => $this->personalPro->id, 'coupon_code' => 'save20'])
            ->assertOk()->assertJsonPath('result', 'checkout');
        [$session] = $this->stripe->callsTo('createCheckoutSession')[0];
        $this->assertSame([['promotion_code' => $promo]], $session['discounts']);
        $this->assertArrayNotHasKey('allow_promotion_codes', $session);
        $this->assertArrayNotHasKey('payment_method_collection', $session);
        $this->assertSame($c['id'], $session['metadata']['coupon_id']);

        // Completion records one redemption.
        $this->stripe->putSubscription(FakeStripeGateway::subscriptionPayload('sub_p', 'price_personal_pro', 'active', $session['subscription_data']['metadata']));
        $this->stripe->sessions['cs_x'] = ['id' => 'cs_x', 'object' => 'checkout.session', 'status' => 'complete', 'customer' => 'cus_p',
            'metadata' => $session['metadata'], 'subscription' => 'sub_p', 'total_details' => ['amount_discount' => 240]];
        $billing = app(BillingService::class);
        $billing->syncCheckoutSession($this->stripe->retrieveCheckoutSession('cs_x'));
        $billing->syncCheckoutSession($this->stripe->retrieveCheckoutSession('cs_x'));
        $this->assertSame(1, Coupon::find($c['id'])->times_redeemed);
        $this->assertDatabaseHas('coupon_redemptions', ['reference' => 'cs_x', 'source' => 'checkout', 'discount_cents' => 240]);
    }

    public function test_code_rules_scope_expiry_and_max(): void
    {
        $c = $this->create(['scope' => 'organization', 'max_redemptions' => 1]);
        $this->postJson("/api/admin/coupons/{$c['id']}/stripe-sync")->assertOk();
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/coupons/check', ['code' => 'SAVE20', 'plan_id' => $this->personalPro->id])
            ->assertStatus(422)->assertJsonPath('errors.coupon_code.0', 'This code is for organization plans only.');
        $this->postJson('/api/coupons/check', ['code' => 'NOPE', 'plan_id' => $this->personalPro->id])
            ->assertStatus(422)->assertJsonPath('errors.coupon_code.0', "This code isn't valid.");

        app(CouponService::class)->record(Coupon::find($c['id']), $user, 'admin');
        $this->postJson('/api/coupons/check', ['code' => 'SAVE20', 'plan_id' => $this->teamPro->id])
            ->assertStatus(422)->assertJsonPath('errors.coupon_code.0', 'This code has been used up.');

        Coupon::find($c['id'])->forceFill(['max_redemptions' => null, 'expires_at' => now()->subDay()])->save();
        $this->postJson('/api/coupons/check', ['code' => 'SAVE20', 'plan_id' => $this->teamPro->id])
            ->assertStatus(422)->assertJsonPath('errors.coupon_code.0', 'This code has expired.');
    }

    public function test_org_preview_and_100_percent_forever_skips_the_card(): void
    {
        $c = $this->create(['code' => 'FREEFOREVER', 'percent_off' => 100, 'duration' => 'forever']);
        $this->assertFalse($c['require_card']); // forever → no card by default
        $this->postJson("/api/admin/coupons/{$c['id']}/stripe-sync")->assertOk();

        $owner = User::factory()->create();
        $org = $this->orgWith($owner);
        Sanctum::actingAs($owner);
        $this->subscribe($org, $this->teamFree, null, ['quantity' => 2]);
        $url = "/api/orgs/{$org->slug}/subscription";

        $this->postJson("{$url}/preview", ['plan_id' => $this->teamPro->id, 'quantity' => 3, 'coupon_code' => 'freeforever'])
            ->assertOk()->assertJsonPath('preview.amount_due_now_cents', 0)
            ->assertJsonPath('preview.coupon.applies', 'now')
            ->assertJsonPath('preview.coupon.discount_cents', 14700);

        $this->putJson($url, ['plan_id' => $this->teamPro->id, 'quantity' => 3, 'coupon_code' => 'FREEFOREVER'])->assertOk();
        [$session] = $this->stripe->callsTo('createCheckoutSession')[0];
        $this->assertSame('if_required', $session['payment_method_collection']);
    }

    public function test_vat_applies_after_the_discount_in_the_preview(): void
    {
        app(Settings::class)->update(['vat_enabled' => true, 'vat_rate' => 5]);
        $c = $this->create(['code' => 'TEAM20']);
        $this->postJson("/api/admin/coupons/{$c['id']}/stripe-sync")->assertOk();
        $owner = User::factory()->create();
        $org = $this->orgWith($owner);
        Sanctum::actingAs($owner);

        // 2 × 49 = 98 → −20% = 78.40 → +5% = 82.32
        $this->postJson("/api/orgs/{$org->slug}/subscription/preview", ['plan_id' => $this->teamPro->id, 'quantity' => 2, 'coupon_code' => 'team20'])
            ->assertOk()->assertJsonPath('preview.amount_due_now_cents', 8232)->assertJsonPath('preview.tax_now_cents', 392);
    }

    public function test_admin_applies_a_coupon_to_an_org_subscription_and_labels(): void
    {
        $c = $this->create(['code' => 'PARTNER50', 'percent_off' => 50, 'duration' => 'forever']);
        $owner = User::factory()->create();
        $org = $this->orgWith($owner);
        $org->forceFill(['stripe_customer_id' => 'cus_org'])->save();
        $this->stripe->putSubscription(FakeStripeGateway::subscriptionPayload('sub_org', 'price_team_pro', 'active', $this->metadataFor($org, $this->teamPro, $owner), null, false, 3));
        app(BillingService::class)->syncSubscription($this->stripe->retrieveSubscription('sub_org'));

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/admin/orgs/{$org->id}/coupon", ['coupon_id' => $c['id'], 'product_id' => $this->product->id])->assertOk();
        $this->assertSame([['sub_org', Coupon::find($c['id'])->stripe_coupon_id]], $this->stripe->callsTo('applySubscriptionCoupon'));
        $this->assertDatabaseHas('coupon_redemptions', ['coupon_id' => $c['id'], 'source' => 'admin', 'applied_by' => $this->admin->id, 'subscribable_id' => $org->id]);

        // No paid subscription → 422.
        $other = $this->orgWith(User::factory()->create());
        $this->postJson("/api/admin/orgs/{$other->id}/coupon", ['coupon_id' => $c['id'], 'product_id' => $this->product->id])->assertStatus(422);

        // Labels + filter.
        $this->putJson("/api/admin/orgs/{$org->id}/label", ['label' => 'partner'])->assertOk()->assertJsonPath('label', 'partner');
        $this->putJson("/api/admin/users/{$owner->id}/label", ['label' => 'demo'])->assertOk();
        $this->putJson("/api/admin/users/{$owner->id}/label", ['label' => 'vip'])->assertStatus(422);
        $this->assertSame([$org->id], array_column($this->getJson('/api/admin/orgs?label=partner')->json('data'), 'id'));
        $this->assertSame([$owner->id], array_column($this->getJson('/api/admin/users?label=demo')->json('data'), 'id'));
    }

    public function test_credit_pack_code_is_priced_locally_and_free_packs_skip_checkout(): void
    {
        app(Settings::class)->update(['credit_packs' => [['credits' => 1000, 'discount_percent' => 0]], 'credit_price' => 10, 'credits_per_price' => 1000]);
        $this->create(['code' => 'PACK25', 'percent_off' => 25, 'applies_to' => 'credits']);
        $this->create(['code' => 'PACKFREE', 'percent_off' => 100, 'applies_to' => 'both']);
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/profile/credits/checkout', ['pack' => 0, 'coupon_code' => 'pack25'])->assertOk();
        [$session] = $this->stripe->callsTo('createCheckoutSession')[0];
        $this->assertSame(750, $session['line_items'][0]['price_data']['unit_amount']);
        $this->assertStringContainsString('PACK25', $session['line_items'][0]['price_data']['product_data']['name']);
        $this->assertSame('250', $session['metadata']['discount_minor']);

        // 100%: credited now, no Checkout, redemption recorded.
        $url = $this->postJson('/api/profile/credits/checkout', ['pack' => 0, 'coupon_code' => 'PACKFREE'])->assertOk()->json('checkout_url');
        $this->assertStringContainsString('topup=success&free=1', $url);
        $this->assertCount(1, $this->stripe->callsTo('createCheckoutSession'));
        $this->assertDatabaseHas('coupon_redemptions', ['source' => 'topup', 'subscribable_id' => $user->id, 'discount_cents' => 1000]);
        $this->assertSame(1000.0, (float) DB::table('credit_lots')->where('reference', 'like', 'coupon:%')->value('credits'));
    }
}
