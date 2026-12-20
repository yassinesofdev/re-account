<?php

namespace Tests\Feature\Credits;

use App\Models\CreditLedgerEntry;
use App\Models\CreditWallet;
use App\Models\Organization;
use App\Models\OrgMember;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Credits\CreditService;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Seats bought mid-month: full (default) / prorated / next period; no claw-back; idempotent. */
class CreditSeatIncreaseTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Subscription $sub;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-01 00:00:00');
        app(Settings::class)->update(['credit_period' => 'calendar']); // Nov 1 → Dec 1 (30 days)
        $product = Product::factory()->create(['slug' => 're-intel']);
        $owner = User::factory()->create();
        $this->org = Organization::factory()->create(['created_by' => $owner->id]);
        OrgMember::create(['org_id' => $this->org->id, 'user_id' => $owner->id, 'role' => 'owner', 'joined_at' => now()]);
        $plan = Plan::factory()->for($product)->organization()->create(['credits_per_seat' => 100]);
        $this->sub = Subscription::factory()->create(['subscribable_type' => Organization::class, 'subscribable_id' => $this->org->id, 'plan_id' => $plan->id, 'quantity' => 3]);
        app(CreditService::class)->grantOrg($this->org, '2026-11'); // owner seat 100, pool 2 × 100
        Carbon::setTestNow('2026-11-16 00:00:00'); // halfway
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pool(): float
    {
        return CreditWallet::where('kind', 'org')->where('org_id', $this->org->id)->sole()->total();
    }

    public function test_default_grants_new_seats_in_full_once(): void
    {
        $this->assertEquals(200, $this->pool());
        $this->sub->update(['quantity' => 5]);
        $this->assertEquals(400, $this->pool());

        // Same quantity again, a decrease, then back up to 5: nothing more, nothing taken back.
        $this->sub->update(['quantity' => 5]);
        $this->sub->update(['quantity' => 4]);
        $this->assertEquals(400, $this->pool());
        $this->sub->update(['quantity' => 5]);
        $this->assertEquals(400, $this->pool());
        // Above the month's high-water mark: only the new seat.
        $this->sub->update(['quantity' => 6]);
        $this->assertEquals(500, $this->pool());

        $grant = CreditLedgerEntry::where('type', 'grant')->orderByDesc('id')->first();
        $this->assertSame(['from' => 5, 'to' => 6, 'mode' => 'full', 'per_seat' => 100], $grant->meta['seat_increase']);
    }

    public function test_prorated_grants_the_rest_of_the_month(): void
    {
        app(Settings::class)->update(['seat_increase_grant' => 'prorated']);
        $this->sub->update(['quantity' => 5]); // 2 × 100 × 15/30 days
        $this->assertEquals(300, $this->pool());
    }

    public function test_next_period_waits_for_the_monthly_grant(): void
    {
        app(Settings::class)->update(['seat_increase_grant' => 'next_period']);
        $this->sub->update(['quantity' => 5]);
        $this->assertEquals(200, $this->pool());

        Carbon::setTestNow('2026-12-01 01:00:00');
        app(CreditService::class)->grantAll();
        $this->assertEquals(400, $this->pool()); // 4 unassigned seats × 100 (unused November credits expired)
    }

    public function test_decrease_shrinks_the_pool_only_from_the_next_month(): void
    {
        $this->sub->update(['quantity' => 2]);
        $this->assertEquals(200, $this->pool());
        Carbon::setTestNow('2026-12-01 01:00:00');
        app(CreditService::class)->grantAll();
        $this->assertEquals(100, $this->pool());
    }

    public function test_members_assigned_mode_and_unentitled_subscriptions_grant_nothing(): void
    {
        app(Settings::class)->update(['seat_credits_count' => 'members_assigned']);
        $this->sub->update(['quantity' => 5]);
        $this->assertEquals(200, $this->pool());

        app(Settings::class)->update(['seat_credits_count' => 'seats_bought']);
        $this->sub->update(['status' => 'canceled']);
        $this->sub->update(['quantity' => 7]);
        $this->assertEquals(200, $this->pool());
    }
}
