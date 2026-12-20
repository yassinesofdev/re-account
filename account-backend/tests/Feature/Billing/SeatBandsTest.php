<?php

namespace Tests\Feature\Billing;

use App\Models\Plan;
use App\Models\User;
use App\Services\Billing\BillingService;
use App\Services\Settings;
use App\Support\SeatPricing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Fakes\FakeStripeGateway;

/**
 * Graduated seat bands for org plans (.project/plans/seat-bands.md).
 */
class SeatBandsTest extends BillingTestCase
{
    private const OWNER_BANDS = [
        ['up_to' => 2, 'flat_cents' => 100000, 'unit_cents' => null],
        ['up_to' => 3, 'flat_cents' => null, 'unit_cents' => 20000],
        ['up_to' => 4, 'flat_cents' => null, 'unit_cents' => 5000],
        ['up_to' => null, 'flat_cents' => null, 'unit_cents' => 4000],
    ];

    public function test_admin_creates_a_banded_org_plan_and_price_cents_is_the_from_price(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));

        $plan = $this->postJson('/api/admin/plans', [
            'product_id' => $this->product->id, 'name' => 'Team bands', 'slug' => 'team-bands',
            'scope' => 'organization', 'billing_period' => 'year', 'min_seats' => 2,
            'price_bands' => self::OWNER_BANDS,
        ])->assertCreated()
            ->assertJsonPath('plan.price_cents', 100000)
            ->assertJsonPath('plan.min_seats', 2)
            ->assertJsonPath('plan.price_bands.3.unit_cents', 4000)
            ->assertJsonPath('plan.price_bands.3.up_to', null)
            ->assertJsonPath('plan.currency', 'usd')
            ->json('plan');

        $model = Plan::find($plan['id']);
        $this->assertSame(129000, $model->totalFor(5));
        $this->assertSame(133000, $model->totalFor(6));
        $this->assertTrue($model->isPaid());

        // Raising min seats moves the from price.
        $this->putJson("/api/admin/plans/{$plan['id']}", ['min_seats' => 3])
            ->assertOk()
            ->assertJsonPath('plan.price_cents', 120000);
    }

    public function test_admin_band_validation(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));
        $base = ['product_id' => $this->product->id, 'name' => 'X', 'scope' => 'organization', 'billing_period' => 'year'];

        $this->postJson('/api/admin/plans', [...$base, 'slug' => 'x1', 'price_bands' => [
            ['up_to' => 3, 'unit_cents' => 100], ['up_to' => 2, 'unit_cents' => 100], ['up_to' => null, 'unit_cents' => 100],
        ]])->assertStatus(422)->assertJsonValidationErrors('price_bands.1.up_to');

        $this->postJson('/api/admin/plans', [...$base, 'slug' => 'x2', 'price_bands' => [['up_to' => 5, 'unit_cents' => 100]]])
            ->assertStatus(422)->assertJsonValidationErrors('price_bands.0.up_to');

        $this->postJson('/api/admin/plans', [...$base, 'slug' => 'x3', 'min_seats' => 0, 'price_bands' => self::OWNER_BANDS])
            ->assertStatus(422)->assertJsonValidationErrors('min_seats');

        $this->postJson('/api/admin/plans', [...$base, 'slug' => 'x4', 'scope' => 'personal', 'price_bands' => self::OWNER_BANDS])
            ->assertStatus(422)->assertJsonValidationErrors('price_bands');
    }

    public function test_legacy_price_cents_on_an_org_plan_becomes_one_band(): void
    {
        $plan = Plan::factory()->for($this->product)->organization()->create(['price_cents' => 3000, 'billing_period' => 'year']);

        $this->assertSame([['up_to' => null, 'flat_cents' => null, 'unit_cents' => 3000]], $plan->price_bands);
        $this->assertSame(6000, $plan->price_cents); // from = 2 seats
        $this->assertSame(15000, $plan->totalFor(5));

        $plan->update(['price_cents' => 4000]);
        $this->assertSame(4000, $plan->fresh()->bands()[0]['unit_cents']);
    }

    public function test_migration_backfill_turns_per_seat_prices_into_one_band_and_keeps_sync(): void
    {
        $id = (string) Str::uuid();
        DB::table('plans')->insert([
            'id' => $id, 'product_id' => $this->product->id, 'name' => 'Old', 'slug' => 'old-team',
            'scope' => 'organization', 'price_cents' => 4900, 'billing_period' => 'quarter', 'is_active' => true,
            'stripe_price_id' => 'price_old', 'stripe_product_id' => 'prod_old',
            'stripe_synced_price_cents' => 4900, 'stripe_synced_billing_period' => 'quarter',
            'stripe_synced_name' => 'Old', 'stripe_synced_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $migration = require database_path('migrations/2026_11_25_000001_add_seat_bands_to_plans.php');
        $migration::backfill();

        $plan = Plan::find($id);
        $this->assertSame([['up_to' => null, 'flat_cents' => null, 'unit_cents' => 4900]], $plan->price_bands);
        $this->assertSame(9800, $plan->price_cents);
        $this->assertSame('usd', $plan->stripe_synced_currency);
        $this->assertSame(Plan::SYNC_SYNCED, $plan->stripe_sync_status);
    }

    public function test_min_seats_is_per_plan(): void
    {
        $owner = User::factory()->create();
        $org = $this->orgWith($owner);
        Sanctum::actingAs($owner);
        $plan = Plan::factory()->for($this->product)->organization()->paid(3000, 'price_min5')
            ->create(['billing_period' => 'year', 'min_seats' => 5]);
        $this->subscribe($org, $this->teamFree, null, ['quantity' => 2]);

        $this->postJson("/api/orgs/{$org->slug}/subscription/preview", ['plan_id' => $plan->id, 'quantity' => 3])
            ->assertStatus(422)->assertJsonValidationErrors('quantity');

        $this->postJson("/api/orgs/{$org->slug}/subscription/preview", ['plan_id' => $plan->id])
            ->assertOk()
            ->assertJsonPath('preview.quantity', 5)
            ->assertJsonPath('preview.recurring_amount_cents', 15000);

        $this->putJson("/api/orgs/{$org->slug}/subscription", ['plan_id' => $plan->id, 'quantity' => 6])
            ->assertOk()
            ->assertJsonPath('min_seats', 5);
    }

    public function test_free_org_plan_cap_is_at_least_min_seats(): void
    {
        config(['billing.free_org_max_seats' => 3]);
        $free = Plan::factory()->for($this->product)->organization()->create(['min_seats' => 4]);

        $this->assertFalse($free->isPaid());
        $this->assertSame(4, $free->seatCap());
    }

    public function test_sync_creates_a_graduated_tiered_price_and_band_changes_replace_it(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));
        $plan = Plan::factory()->for($this->product)->organization()
            ->create(['name' => 'Bands', 'billing_period' => 'year', 'price_bands' => self::OWNER_BANDS]);
        $this->assertSame(Plan::SYNC_NOT_SYNCED, $plan->stripe_sync_status);

        $this->postJson("/api/admin/plans/{$plan->id}/stripe-sync")
            ->assertOk()->assertJsonPath('plan.stripe_sync_status', 'synced');

        [, , $amount, $currency, $interval] = $this->stripe->callsTo('createProductAndPrice')[0];
        $this->assertSame(SeatPricing::normalize(self::OWNER_BANDS), $amount);
        $this->assertSame(['usd', 'year'], [$currency, $interval]);

        $plan->refresh();
        $first = $plan->stripe_price_id;
        $this->assertSame('tiered', $this->stripe->prices[$first]['billing_scheme']);
        $this->assertSame('graduated', $this->stripe->prices[$first]['tiers_mode']);

        // Edit one band → out of sync → a new Price, the old one archived.
        $bands = self::OWNER_BANDS;
        $bands[3]['unit_cents'] = 3500;
        $this->putJson("/api/admin/plans/{$plan->id}", ['price_bands' => $bands])
            ->assertOk()->assertJsonPath('plan.stripe_sync_status', 'out_of_sync');

        $this->postJson("/api/admin/plans/{$plan->id}/stripe-sync")->assertOk()->assertJsonPath('plan.stripe_sync_status', 'synced');
        $this->assertNotSame($first, $plan->fresh()->stripe_price_id);
        $this->assertSame([[$first]], $this->stripe->callsTo('deactivatePrice'));
    }

    public function test_currency_change_marks_plans_out_of_sync(): void
    {
        $plan = Plan::factory()->for($this->product)->organization()->paid(3000, 'price_cur')->create(['billing_period' => 'year']);
        $plan->forceFill([
            'stripe_synced_price_cents' => $plan->price_cents, 'stripe_synced_price_bands' => $plan->bands(),
            'stripe_synced_currency' => 'usd', 'stripe_synced_billing_period' => 'year',
            'stripe_synced_name' => $plan->name, 'stripe_synced_at' => now(),
        ])->save();
        $this->assertSame(Plan::SYNC_SYNCED, $plan->fresh()->stripe_sync_status);

        app(Settings::class)->update(['currency' => 'aed']);

        $this->assertSame(Plan::SYNC_OUT_OF_SYNC, Plan::find($plan->id)->stripe_sync_status);
    }

    public function test_manual_link_to_a_tiered_price_is_verified_by_its_tiers(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));
        $this->stripe->storePrice('price_tiered', 'prod_t', self::OWNER_BANDS, 'usd', 'year');

        $this->postJson('/api/admin/plans', [
            'product_id' => $this->product->id, 'name' => 'Linked', 'slug' => 'linked', 'scope' => 'organization',
            'billing_period' => 'year', 'price_bands' => self::OWNER_BANDS, 'stripe_price_id' => 'price_tiered',
        ])->assertCreated()->assertJsonPath('plan.stripe_sync_status', 'synced');

        $this->postJson('/api/admin/plans', [
            'product_id' => $this->product->id, 'name' => 'Linked 2', 'slug' => 'linked-2', 'scope' => 'organization',
            'billing_period' => 'year', 'price_bands' => SeatPricing::single(4000), 'stripe_price_id' => 'price_other',
        ])->assertCreated()->assertJsonPath('plan.stripe_sync_status', 'out_of_sync');
    }

    public function test_banded_preview_and_add_seats_charge_the_band_difference(): void
    {
        $owner = User::factory()->create();
        $org = $this->orgWith($owner);
        Sanctum::actingAs($owner);
        $plan = Plan::factory()->for($this->product)->organization()
            ->create(['name' => 'Bands', 'billing_period' => 'year', 'price_bands' => self::OWNER_BANDS, 'stripe_price_id' => 'price_bands', 'stripe_product_id' => 'prod_b']);
        $this->stripe->storePrice('price_bands', 'prod_b', self::OWNER_BANDS, 'usd', 'year');
        $this->subscribe($org, $this->teamFree, null, ['quantity' => 2]);
        $url = "/api/orgs/{$org->slug}/subscription";

        // Subscribe: the full first-year total for 5 seats.
        $this->postJson("{$url}/preview", ['plan_id' => $plan->id, 'quantity' => 5])
            ->assertOk()
            ->assertJsonPath('preview.action', 'subscribe')
            ->assertJsonPath('preview.amount_due_now_cents', 129000)
            ->assertJsonPath('preview.recurring_amount_cents', 129000)
            ->assertJsonPath('preview.unit_amount_cents', 4000)
            ->assertJsonPath('preview.breakdown.0.amount_cents', 100000)
            ->assertJsonPath('preview.min_seats', 2);

        $this->putJson($url, ['plan_id' => $plan->id, 'quantity' => 5])->assertOk()->assertJsonPath('result', 'checkout');
        $this->assertSame([['price' => 'price_bands', 'quantity' => 5]], $this->stripe->callsTo('createCheckoutSession')[0][0]['line_items']);

        // Now paying for 5 seats; half the year left (fake proration 0.5).
        $org->forceFill(['stripe_customer_id' => 'cus_org'])->save();
        $this->stripe->putSubscription(FakeStripeGateway::subscriptionPayload('sub_org', 'price_bands', 'active', $this->metadataFor($org, $plan, $owner), now()->addMonths(6)->getTimestamp(), false, 5));
        app(BillingService::class)->syncSubscription($this->stripe->retrieveSubscription('sub_org'));

        $preview = $this->postJson("{$url}/preview", ['plan_id' => $plan->id, 'quantity' => 6])
            ->assertOk()
            ->assertJsonPath('preview.action', 'add_seats')
            ->assertJsonPath('preview.amount_due_now_cents', 2000) // (1,330 − 1,290) × ½
            ->assertJsonPath('preview.recurring_amount_cents', 133000)
            ->json('preview');

        $this->putJson($url, ['plan_id' => $plan->id, 'quantity' => 6, 'proration_date' => $preview['proration_date']])->assertOk();
        $this->assertSame(2000, end($this->stripe->invoices)['amount_due']);
    }

    public function test_add_seats_while_a_reduction_is_pending_previews_against_the_paid_seats(): void
    {
        $owner = User::factory()->create();
        $org = $this->orgWith($owner);
        Sanctum::actingAs($owner);
        $plan = Plan::factory()->for($this->product)->organization()
            ->create(['name' => 'Bands', 'billing_period' => 'year', 'price_bands' => self::OWNER_BANDS, 'stripe_price_id' => 'price_bands', 'stripe_product_id' => 'prod_b']);
        $this->stripe->storePrice('price_bands', 'prod_b', self::OWNER_BANDS, 'usd', 'year');
        $org->forceFill(['stripe_customer_id' => 'cus_org'])->save();
        $this->stripe->putSubscription(FakeStripeGateway::subscriptionPayload('sub_org', 'price_bands', 'active', $this->metadataFor($org, $plan, $owner), now()->addMonths(6)->getTimestamp(), false, 6));
        $billing = app(BillingService::class);
        $billing->syncSubscription($this->stripe->retrieveSubscription('sub_org'));
        $url = "/api/orgs/{$org->slug}/subscription";

        // 6 → 3 at renewal (pending), then ask for 7 now.
        $this->putJson($url, ['plan_id' => $plan->id, 'quantity' => 3])->assertOk()->assertJsonPath('result', 'scheduled');

        $preview = $this->postJson("{$url}/preview", ['plan_id' => $plan->id, 'quantity' => 7])
            ->assertOk()
            ->assertJsonPath('preview.action', 'add_seats')
            ->assertJsonPath('preview.amount_due_now_cents', 2000) // (1,370 − 1,330) × ½
            ->json('preview');
        $this->assertSame([['id' => 'si_sub_org', 'quantity' => 7]], $this->stripe->callsTo('previewInvoice')[0][0]['subscription_details']['items']);

        $this->putJson($url, ['plan_id' => $plan->id, 'quantity' => 7, 'proration_date' => $preview['proration_date']])->assertOk();
        $this->assertSame(2000, end($this->stripe->invoices)['amount_due']);
    }
}
