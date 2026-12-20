<?php

namespace Tests\Feature\Credits;

use App\Models\CreditLedgerEntry;
use App\Models\CreditWallet;
use App\Models\Organization;
use App\Models\OrgMember;
use App\Models\OrgMemberProduct;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

/** Credits phase 1: settings, grants, balance, usage (.project/plans/credits.md). */
class CreditsTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    private const H = ['X-Product-Secret' => 'product-secret', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-15 10:00:00');
        $this->product = Product::factory()->create(['slug' => 're-intel']);
        // Round numbers: $1 = 100 credits; 1M input tokens = $10 → 1,000 credits.
        // The phase-1 tests below use calendar months and assigned members; the billing-date and
        // seats-bought defaults have their own tests at the end.
        app(Settings::class)->update([
            'credit_period' => 'calendar', 'seat_credits_count' => 'members_assigned',
            'credit_price' => 1, 'credits_per_price' => 100,
            'meters' => ['ai.answer' => ['label' => 'AI answer', 'product' => 're-intel', 'prices' => ['input_tokens' => 10, 'output_tokens' => 50]]],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function org(int $members, int $included = 0, int $perSeat = 0): array
    {
        $owner = User::factory()->create();
        $org = Organization::factory()->create(['created_by' => $owner->id]);
        OrgMember::create(['org_id' => $org->id, 'user_id' => $owner->id, 'role' => 'owner', 'joined_at' => now()]);
        $plan = Plan::factory()->for($this->product)->organization()->create(['included_credits' => $included, 'credits_per_seat' => $perSeat]);
        Subscription::factory()->create(['subscribable_type' => Organization::class, 'subscribable_id' => $org->id, 'plan_id' => $plan->id, 'quantity' => 5]);
        // The subscription hook gives the owner a seat.
        $users = [$owner];
        foreach (range(1, $members) as $i) {
            $u = User::factory()->create();
            OrgMember::create(['org_id' => $org->id, 'user_id' => $u->id, 'role' => 'member', 'joined_at' => now()]);
            OrgMemberProduct::create(['org_id' => $org->id, 'user_id' => $u->id, 'product_id' => $this->product->id]);
            $users[] = $u;
        }

        return [$org, $users, $plan];
    }

    private function solo(int $included = 0, int $perSeat = 0): User
    {
        $user = User::factory()->create();
        $plan = Plan::factory()->for($this->product)->create(['included_credits' => $included, 'credits_per_seat' => $perSeat]);
        Subscription::factory()->create(['subscribable_type' => User::class, 'subscribable_id' => $user->id, 'plan_id' => $plan->id]);

        return $user;
    }

    private function balance(User $u, ?Organization $org = null)
    {
        return $this->getJson('/api/product/credits/balance?'.http_build_query(array_filter(['product' => 're-intel', 'user_id' => $u->id, 'org_id' => $org?->id])), self::H);
    }

    private function usage(User $u, ?Organization $org, array $usage, ?string $key = null, string $meter = 'ai.answer')
    {
        return $this->postJson('/api/product/credits/usage', array_filter([
            'product' => 're-intel', 'user_id' => $u->id, 'org_id' => $org?->id, 'meter' => $meter,
            'usage' => $usage, 'idempotency_key' => $key ?? (string) Str::uuid(),
        ]), self::H);
    }

    public function test_product_endpoints_need_the_product_secret(): void
    {
        $u = $this->solo(100);
        $this->getJson('/api/product/credits/balance?product=re-intel&user_id='.$u->id, ['Accept' => 'application/json'])->assertStatus(401);
        $this->getJson('/api/product/credits/balance?product=re-intel&user_id='.$u->id, ['X-Product-Secret' => 'nope', 'Accept' => 'application/json'])->assertStatus(401);
        $this->postJson('/api/product/credits/usage', ['product' => 're-intel', 'user_id' => $u->id, 'meter' => 'ai.answer', 'usage' => ['input_tokens' => 1], 'idempotency_key' => 'k'], ['Accept' => 'application/json'])->assertStatus(401);
        $this->getJson('/api/product/settings?product=re-intel', ['Accept' => 'application/json'])->assertStatus(401);
    }

    public function test_product_settings_come_from_admin_settings(): void
    {
        $this->getJson('/api/product/settings?product=re-intel', self::H)->assertOk()
            ->assertExactJson(['credits_enforced' => false, 'ai_rate_per_minute' => 6, 'ai_rate_per_day' => 100, 'session_check_seconds' => 60, 'session_fail_open_minutes' => 15, 'session_days' => 7]);

        app(Settings::class)->update(['credits_enforced' => true, 'ai_rate_per_minute' => 3, 'ai_rate_per_day' => 40, 'session_check_seconds' => 60, 'session_fail_open_minutes' => 15]);
        $this->getJson('/api/product/settings?product=re-intel', self::H)->assertOk()
            ->assertExactJson(['credits_enforced' => true, 'ai_rate_per_minute' => 3, 'ai_rate_per_day' => 40, 'session_check_seconds' => 60, 'session_fail_open_minutes' => 15, 'session_days' => 7]);
    }

    public function test_solo_user_gets_included_plus_seat_credits_and_spends_them(): void
    {
        $u = $this->solo(100, 50);
        $this->balance($u)->assertOk()->assertJson(['can_ask' => true, 'context' => 'personal', 'balance' => 150, 'enforced' => false, 'period' => '2026-11', 'seat_balance' => null]);

        // 10k input ($0.10 = 10 credits) + 2k output ($0.10 = 10 credits) = 20 credits.
        $this->usage($u, null, ['input_tokens' => 10000, 'output_tokens' => 2000, 'ignored_field' => 999])
            ->assertCreated()->assertJson(['charged' => 20, 'balance' => 130, 'can_ask' => true, 'duplicate' => false]);
    }

    public function test_usage_may_go_negative_and_then_blocks_asking(): void
    {
        $u = $this->solo(10);
        $this->usage($u, null, ['output_tokens' => 4000])->assertCreated()->assertJson(['charged' => 20, 'balance' => -10, 'can_ask' => false]);
        $this->balance($u)->assertJson(['can_ask' => false, 'balance' => -10]);
    }

    public function test_zero_balance_cannot_ask(): void
    {
        $u = $this->solo(0);
        $this->balance($u)->assertJson(['can_ask' => false, 'balance' => 0]);
    }

    public function test_idempotency_key_deducts_once(): void
    {
        $u = $this->solo(100);
        $this->usage($u, null, ['input_tokens' => 100000], 'turn-1')->assertCreated()->assertJson(['charged' => 100, 'balance' => 0]);
        $this->usage($u, null, ['input_tokens' => 100000], 'turn-1')->assertOk()->assertJson(['duplicate' => true, 'charged' => 100, 'balance' => 0]);
        $this->assertSame(1, CreditLedgerEntry::where('type', 'usage')->count());
    }

    public function test_feel_setting_changes_credit_count_not_real_price(): void
    {
        app(Settings::class)->update(['credits_per_price' => 1000]);
        $u = $this->solo(1000);
        // Same $0.10 of usage = 100 credits at $1 = 1,000 credits.
        $this->usage($u, null, ['input_tokens' => 10000])->assertJson(['charged' => 100, 'balance' => 900]);
    }

    public function test_unknown_meter_user_org_and_wrong_product(): void
    {
        $u = $this->solo(100);
        $this->usage($u, null, ['input_tokens' => 1], null, 'nope')->assertStatus(422)->assertJson(['code' => 'unknown_meter']);
        $this->balance(new User(['id' => (string) Str::uuid()]))->assertStatus(422);
        $this->getJson('/api/product/credits/balance?product=re-intel&user_id='.Str::uuid(), self::H)->assertStatus(422)->assertJson(['code' => 'unknown_user']);
        $this->getJson('/api/product/credits/balance?product=re-intel&user_id='.$u->id.'&org_id='.Str::uuid(), self::H)->assertStatus(422)->assertJson(['code' => 'unknown_org']);

        Product::factory()->create(['slug' => 'roleplay']);
        $this->postJson('/api/product/credits/usage', ['product' => 'roleplay', 'user_id' => $u->id, 'meter' => 'ai.answer', 'usage' => ['input_tokens' => 1], 'idempotency_key' => 'x'], self::H)
            ->assertStatus(422)->assertJson(['code' => 'meter_not_for_product']);
    }

    public function test_per_seat_mode_spends_seat_then_pool_then_goes_negative_on_the_seat(): void
    {
        [$org, $users] = $this->org(2, included: 30, perSeat: 20);
        [$owner, $a, $b] = $users;

        $this->balance($a, $org)->assertJson(['can_ask' => true, 'context' => 'org', 'seat_balance' => 20, 'pool_balance' => 30, 'balance' => 50]);
        $this->assertSame(3, CreditWallet::where('kind', 'seat')->where('org_id', $org->id)->count()); // owner + 2

        // 40 credits: 20 from A's seat, 20 from the pool.
        $this->usage($a, $org, ['output_tokens' => 8000])->assertJson(['charged' => 40, 'seat_balance' => 0, 'pool_balance' => 10, 'balance' => 10]);
        // 30 more: 10 from the pool, 20 overshoot on A's own seat.
        $this->usage($a, $org, ['output_tokens' => 6000])->assertJson(['seat_balance' => -20, 'pool_balance' => 0, 'can_ask' => false]);
        // B still has their own seat credits.
        $this->balance($b, $org)->assertJson(['seat_balance' => 20, 'pool_balance' => 0, 'can_ask' => true]);
    }

    public function test_pooled_mode_puts_seat_credits_in_the_pool(): void
    {
        app(Settings::class)->update(['seat_credits_mode' => 'pooled']);
        [$org, $users] = $this->org(2, included: 30, perSeat: 20);

        // 30 + 3 seats × 20 = 90, no seat wallets.
        $this->balance($users[1], $org)->assertJson(['seat_balance' => null, 'pool_balance' => 90, 'balance' => 90]);
        $this->assertSame(0, CreditWallet::where('kind', 'seat')->count());
        $this->usage($users[1], $org, ['output_tokens' => 20000])->assertJson(['charged' => 100, 'pool_balance' => -10, 'can_ask' => false]);
        $this->balance($users[2], $org)->assertJson(['can_ask' => false]);
    }

    public function test_member_added_mid_month_gets_their_seat_allowance(): void
    {
        [$org] = $this->org(1, perSeat: 20);
        $this->artisan('credits:grant')->assertSuccessful();

        $late = User::factory()->create();
        OrgMember::create(['org_id' => $org->id, 'user_id' => $late->id, 'role' => 'member', 'joined_at' => now()]);
        OrgMemberProduct::create(['org_id' => $org->id, 'user_id' => $late->id, 'product_id' => $this->product->id]);
        $this->balance($late, $org)->assertJson(['seat_balance' => 20]);
        // No double grant.
        $this->balance($late, $org)->assertJson(['seat_balance' => 20]);
    }

    public function test_monthly_reset_expires_unused_included_credits_and_keeps_debt(): void
    {
        $saver = $this->solo(100);
        $debtor = $this->solo(10);
        $this->balance($saver);
        $this->usage($debtor, null, ['output_tokens' => 6000]); // 30 → -20

        Carbon::setTestNow('2026-12-01 00:10:00');
        $this->artisan('credits:grant')->assertSuccessful();

        $this->balance($saver)->assertJson(['balance' => 100, 'period' => '2026-12']);
        $this->balance($debtor)->assertJson(['balance' => -10]); // -20 + 10
        $w = CreditWallet::where('user_id', $saver->id)->first();
        $this->assertSame(['grant', 'expire', 'grant'], $w->entries()->orderBy('id')->pluck('type')->all());
    }

    public function test_never_mode_rolls_included_credits_over(): void
    {
        app(Settings::class)->update(['included_credits_expiry' => ['mode' => 'never']]);
        $u = $this->solo(100);
        $this->balance($u);
        Carbon::setTestNow('2026-12-02 00:00:00');
        $this->balance($u)->assertJson(['balance' => 200]);
    }

    public function test_grant_job_is_idempotent_and_skips_cancelled_subscriptions(): void
    {
        $u = $this->solo(100);
        $cancelled = $this->solo(100);
        Subscription::where('subscribable_id', $cancelled->id)->update(['status' => 'canceled']);

        $this->artisan('credits:grant')->assertSuccessful();
        $this->artisan('credits:grant')->assertSuccessful();

        $this->assertSame(1, CreditLedgerEntry::where('type', 'grant')->count());
        $this->balance($cancelled)->assertJson(['balance' => 0, 'can_ask' => false]);
        $this->balance($u)->assertJson(['balance' => 100]);
    }

    public function test_ledger_is_append_only(): void
    {
        $u = $this->solo(100);
        $this->balance($u);
        $entry = CreditLedgerEntry::first();

        $this->expectException(LogicException::class);
        $entry->update(['amount' => 1]);
    }

    // ---- Seats bought (default) ---------------------------------------------

    public function test_seats_bought_per_seat_mode_sends_unassigned_seat_credits_to_the_pool(): void
    {
        app(Settings::class)->update(['seat_credits_count' => 'seats_bought']);
        // quantity 5, assigned 3 (owner + 2): 3 seat wallets × 20, pool 30 + 2 × 20.
        [$org, $users] = $this->org(2, included: 30, perSeat: 20);
        $this->balance($users[1], $org)->assertJson(['seat_balance' => 20, 'pool_balance' => 70]);

        // Assigned after this period's grant: no seat credits until the next period (its seat's
        // credits are already in the pool), so the member spends from the pool.
        $late = User::factory()->create();
        OrgMember::create(['org_id' => $org->id, 'user_id' => $late->id, 'role' => 'member', 'joined_at' => now()]);
        OrgMemberProduct::create(['org_id' => $org->id, 'user_id' => $late->id, 'product_id' => $this->product->id]);
        $this->balance($late, $org)->assertJson(['seat_balance' => null, 'pool_balance' => 70, 'can_ask' => true]);
    }

    public function test_seats_bought_pooled_mode_uses_the_quantity(): void
    {
        app(Settings::class)->update(['seat_credits_count' => 'seats_bought', 'seat_credits_mode' => 'pooled']);
        [$org, $users] = $this->org(1, included: 30, perSeat: 20); // quantity 5, 2 assigned
        $this->balance($users[1], $org)->assertJson(['seat_balance' => null, 'pool_balance' => 130]);
    }

    // ---- Billing-date credit months (default) -------------------------------

    public function test_billing_date_month_follows_the_subscription_start(): void
    {
        app(Settings::class)->update(['credit_period' => 'billing_date']);
        Carbon::setTestNow('2026-10-20 09:00:00');
        $u = $this->solo(100);
        Carbon::setTestNow('2026-11-15 10:00:00');

        // Started Oct 20 → this credit month is Oct 20 – Nov 20.
        $this->balance($u)->assertJson(['period' => '2026-10-20', 'resets_at' => '2026-11-20T09:00:00.000000Z', 'balance' => 100]);
        $this->usage($u, null, ['output_tokens' => 2000]); // -10

        Carbon::setTestNow('2026-11-20 08:59:00');
        $this->balance($u)->assertJson(['period' => '2026-10-20', 'balance' => 90]);
        Carbon::setTestNow('2026-11-20 09:00:00');
        $this->balance($u)->assertJson(['period' => '2026-11-20', 'resets_at' => '2026-12-20T09:00:00.000000Z', 'balance' => 100]);
    }

    public function test_billing_date_uses_stripe_period_end_and_month_end_anchors(): void
    {
        app(Settings::class)->update(['credit_period' => 'billing_date']);
        $u = $this->solo(100);
        // Stripe renews on Jan 31 → credit months end on the 31st, or the month's last day.
        Subscription::where('subscribable_id', $u->id)->update(['current_period_end' => '2027-01-31 12:00:00']);
        Carbon::setTestNow('2027-02-10 00:00:00');
        $this->balance($u)->assertJson(['period' => '2027-01-31', 'resets_at' => '2027-02-28T12:00:00.000000Z']);
        Carbon::setTestNow('2027-03-01 00:00:00');
        $this->balance($u)->assertJson(['period' => '2027-02-28', 'resets_at' => '2027-03-31T12:00:00.000000Z']);
    }

    public function test_calendar_setting_resets_on_the_first(): void
    {
        $u = $this->solo(100); // setUp: calendar
        $this->balance($u)->assertJson(['period' => '2026-11', 'resets_at' => '2026-12-01T00:00:00.000000Z']);
    }

    public function test_ask_threshold_setting_decides_can_ask_and_usage_still_goes_negative(): void
    {
        $u = $this->solo(10);
        $this->balance($u)->assertJson(['balance' => 10, 'can_ask' => true]); // default threshold 0

        app(Settings::class)->update(['credit_ask_min_balance' => 10]);
        $this->balance($u)->assertJson(['balance' => 10, 'can_ask' => false]); // at the threshold: no

        app(Settings::class)->update(['credit_ask_min_balance' => -5]);
        // Post-paid: the answer is charged afterwards, even past zero (20 credits on a balance of 10).
        $this->usage($u, null, ['output_tokens' => 4000])->assertJson(['balance' => -10, 'can_ask' => false]);
        app(Settings::class)->update(['credit_ask_min_balance' => -20]);
        $this->balance($u)->assertJson(['balance' => -10, 'can_ask' => true]); // above a negative threshold
    }
}
