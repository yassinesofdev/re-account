<?php

namespace Tests\Feature\Credits;

use App\Models\CreditLedgerEntry;
use App\Models\CreditLot;
use App\Models\CreditWallet;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Credits\CreditService;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** included_credits_expiry: month_end (default) | months (lots) | never (carry over). */
class CreditIncludedExpiryTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-15 10:00:00');
        app(Settings::class)->update([
            'credit_period' => 'calendar',
            'meters' => ['ai.answer' => ['label' => 'AI', 'product' => 're-intel', 'prices' => ['output_tokens' => 50]]],
        ]);
        $product = Product::factory()->create(['slug' => 're-intel']);
        $this->user = User::factory()->create();
        $plan = Plan::factory()->for($product)->create(['included_credits' => 100]);
        Subscription::factory()->create(['subscribable_type' => User::class, 'subscribable_id' => $this->user->id, 'plan_id' => $plan->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function balance(): float
    {
        return app(CreditService::class)->balance($this->user, null)['balance'];
    }

    public function test_default_is_month_end(): void
    {
        $this->assertSame(['mode' => 'month_end', 'months' => null], app(Settings::class)->get('included_credits_expiry'));
        $this->assertEquals(100, $this->balance());
        Carbon::setTestNow('2026-12-01 01:00:00');
        $this->assertEquals(100, $this->balance()); // November's 100 expired, December's 100 granted
        $this->assertSame(0, CreditLot::count());
    }

    public function test_never_carries_over(): void
    {
        app(Settings::class)->update(['included_credits_expiry' => ['mode' => 'never']]);
        $this->assertEquals(100, $this->balance());
        Carbon::setTestNow('2026-12-01 01:00:00');
        $this->assertEquals(200, $this->balance());
        $this->artisan('credits:expire')->expectsOutput('Expired lots: 0');
    }

    public function test_months_mode_grants_lots_that_expire_after_n_months(): void
    {
        app(Settings::class)->update(['included_credits_expiry' => ['mode' => 'months', 'months' => 2]]);
        $this->assertEquals(100, $this->balance()); // Nov 15 grant, expires Jan 15
        $lot = CreditLot::sole();
        $this->assertSame('included', $lot->bucket);
        $this->assertSame('2027-01-15', $lot->expires_at->toDateString());

        // Spending uses the oldest monthly lot.
        $this->postJson('/api/product/credits/usage', ['product' => 're-intel', 'user_id' => $this->user->id, 'meter' => 'ai.answer', 'usage' => ['output_tokens' => 6000], 'idempotency_key' => 'u1'], ['X-Product-Secret' => 'product-secret', 'Accept' => 'application/json'])
            ->assertCreated()->assertJson(['balance' => 70]);
        $this->assertEquals(70, $lot->fresh()->remaining);

        Carbon::setTestNow('2026-12-01 01:00:00');
        $this->assertEquals(170, $this->balance()); // not wiped at the month end; December adds 100
        Carbon::setTestNow('2027-01-16 00:00:00');
        $this->artisan('credits:expire')->expectsOutput('Expired lots: 1');
        $this->assertEquals(100, CreditWallet::where('user_id', $this->user->id)->sole()->included_balance);
        $this->assertEquals(-70, CreditLedgerEntry::where('type', 'expire')->sole()->amount);
    }

    public function test_switching_months_to_month_end_closes_the_lots(): void
    {
        app(Settings::class)->update(['included_credits_expiry' => ['mode' => 'months', 'months' => 6]]);
        $this->balance();
        app(Settings::class)->update(['included_credits_expiry' => ['mode' => 'month_end']]);
        Carbon::setTestNow('2026-12-01 01:00:00');
        $this->assertEquals(100, $this->balance());
        $this->assertNotNull(CreditLot::sole()->expired_at);
    }

    public function test_admin_validation(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));
        $this->putJson('/api/admin/credits/settings', ['included_credits_expiry' => ['mode' => 'months']])
            ->assertStatus(422)->assertJsonValidationErrors(['included_credits_expiry.months']);
        $this->putJson('/api/admin/credits/settings', ['included_credits_expiry' => ['mode' => 'sometimes']])
            ->assertStatus(422);
        $this->putJson('/api/admin/credits/settings', ['included_credits_expiry' => ['mode' => 'never', 'months' => 5]])
            ->assertOk()->assertJsonPath('settings.included_credits_expiry', ['mode' => 'never', 'months' => null]);
    }
}
