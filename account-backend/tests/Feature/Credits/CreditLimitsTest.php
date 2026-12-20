<?php

namespace Tests\Feature\Credits;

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
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Per-member monthly pool limits: unlimited / N / no pool access, default from a setting. */
class CreditLimitsTest extends TestCase
{
    use RefreshDatabase;

    private const H = ['X-Product-Secret' => 'product-secret', 'Accept' => 'application/json'];

    private Organization $org;

    private User $owner;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-15 10:00:00');
        $product = Product::factory()->create(['slug' => 're-intel']);
        app(Settings::class)->update([
            'credit_period' => 'calendar',
            'meters' => ['ai.answer' => ['label' => 'AI', 'product' => 're-intel', 'prices' => ['output_tokens' => 50]]],
        ]);
        $this->owner = User::factory()->create();
        $this->member = User::factory()->create();
        $this->org = Organization::factory()->create(['created_by' => $this->owner->id]);
        OrgMember::create(['org_id' => $this->org->id, 'user_id' => $this->owner->id, 'role' => 'owner', 'joined_at' => now()]);
        OrgMember::create(['org_id' => $this->org->id, 'user_id' => $this->member->id, 'role' => 'member', 'joined_at' => now()]);
        // Pool 100 (plan credits), member seat 20.
        $plan = Plan::factory()->for($product)->organization()->create(['included_credits' => 100, 'credits_per_seat' => 20]);
        Subscription::factory()->create(['subscribable_type' => Organization::class, 'subscribable_id' => $this->org->id, 'plan_id' => $plan->id, 'quantity' => 2]);
        OrgMemberProduct::create(['org_id' => $this->org->id, 'user_id' => $this->member->id, 'product_id' => $product->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function balance()
    {
        return $this->getJson('/api/product/credits/balance?product=re-intel&user_id='.$this->member->id.'&org_id='.$this->org->id, self::H);
    }

    private function spend(int $outputTokens, string $key)
    {
        return $this->postJson('/api/product/credits/usage', ['product' => 're-intel', 'user_id' => $this->member->id, 'org_id' => $this->org->id, 'meter' => 'ai.answer', 'usage' => ['output_tokens' => $outputTokens], 'idempotency_key' => $key], self::H);
    }

    private function setLimit(array $body)
    {
        Sanctum::actingAs($this->owner);

        return $this->putJson("/api/orgs/{$this->org->slug}/credits/limits/{$this->member->id}", $body);
    }

    public function test_default_is_unlimited(): void
    {
        $this->balance()->assertJson(['seat_balance' => 20, 'pool_balance' => 100, 'balance' => 120, 'pool_limit' => ['limit' => null]]);
    }

    public function test_a_limit_caps_pool_spending_and_can_ask(): void
    {
        $this->setLimit(['mode' => 'limit', 'amount' => 30])->assertOk()->assertJson(['pool_limit' => ['limit' => 30, 'is_default' => false]]);
        $this->balance()->assertJson(['balance' => 50, 'pool_limit' => ['remaining' => 30]]); // 20 seat + 30 of the pool

        // 40 credits: 20 seat + 20 pool (10 left of the limit).
        $this->spend(8000, 'a')->assertJson(['balance' => 10, 'pool_limit' => ['used' => 20, 'remaining' => 10]]);
        // 30 more: 10 pool (limit reached), 20 overshoot on the member's own seat.
        $this->spend(6000, 'b')->assertJson(['seat_balance' => -20, 'pool_balance' => 70, 'can_ask' => false]);
    }

    public function test_member_limits_table_shows_total_use_and_pool_use(): void
    {
        $this->setLimit(['mode' => 'limit', 'amount' => 30])->assertOk();
        $this->spend(8000, 'a')->assertCreated(); // 40 credits: 20 from the seat + 20 from the pool

        $res = $this->getJson("/api/orgs/{$this->org->slug}/credits")->assertOk();
        $row = collect($res->json('members'))->firstWhere('user.id', $this->member->id);
        $this->assertEquals(40, $row['used_this_period'], 'seat + pool');
        $this->assertEquals(20, $row['pool_limit']['used'], 'pool part only');
        $this->assertEquals(30, $row['pool_limit']['limit']);
        // Same number as "By member".
        $this->assertEquals(40, collect($res->json('usage_by_member'))->firstWhere('user.id', $this->member->id)['credits']);
        $this->assertEquals(0, collect($res->json('members'))->firstWhere('user.id', $this->owner->id)['used_this_period']);
    }

    public function test_no_pool_access_means_seat_credits_only(): void
    {
        $this->setLimit(['mode' => 'none'])->assertOk();
        $this->balance()->assertJson(['balance' => 20]);
        $this->spend(6000, 'a')->assertJson(['seat_balance' => -10, 'pool_balance' => 100, 'can_ask' => false]);
    }

    public function test_org_default_limit_and_reset_to_default(): void
    {
        Sanctum::actingAs($this->owner);
        $this->putJson("/api/orgs/{$this->org->slug}/credits/settings", ['member_limit' => 0])->assertOk()
            ->assertJsonPath('settings.member_limit', 0);
        $this->balance()->assertJson(['balance' => 20, 'pool_limit' => ['limit' => 0]]);

        $this->setLimit(['mode' => 'unlimited'])->assertOk();
        $this->balance()->assertJson(['balance' => 120]);
        $this->setLimit(['mode' => 'default'])->assertOk()->assertJson(['pool_limit' => ['is_default' => true, 'limit' => 0]]);
    }

    public function test_org_settings_alerts_and_analytics(): void
    {
        Sanctum::actingAs($this->owner);
        $this->getJson("/api/orgs/{$this->org->slug}/credits")->assertOk()
            ->assertJsonPath('settings.member_limit', null)
            ->assertJsonPath('settings.alert_thresholds_custom', false)
            ->assertJsonCount(6, 'analytics.monthly')
            ->assertJsonCount(30, 'analytics.daily');

        $this->putJson("/api/orgs/{$this->org->slug}/credits/settings", ['alert_thresholds' => [50, 90, 90]])->assertOk()
            ->assertJsonPath('settings.alert_thresholds', [50, 90])->assertJsonPath('settings.alert_thresholds_custom', true);
        $this->putJson("/api/orgs/{$this->org->slug}/credits/settings", ['alert_thresholds' => null])->assertOk()
            ->assertJsonPath('settings.alert_thresholds_custom', false);

        $this->spend(6000, 'x'); // 30 credits
        $this->getJson("/api/orgs/{$this->org->slug}/credits")->assertJsonPath('analytics.daily.14.credits', 30)
            ->assertJsonPath('analytics.monthly.5.credits', 30);

        Sanctum::actingAs($this->member);
        $this->putJson("/api/orgs/{$this->org->slug}/credits/settings", ['member_limit' => 5])->assertForbidden();
    }

    public function test_only_owners_and_admins_set_limits_and_see_them(): void
    {
        Sanctum::actingAs($this->member);
        $this->putJson("/api/orgs/{$this->org->slug}/credits/limits/{$this->member->id}", ['mode' => 'none'])->assertForbidden();

        $this->setLimit(['mode' => 'limit'])->assertStatus(422);
        $this->getJson("/api/orgs/{$this->org->slug}/credits")->assertOk()
            ->assertJsonPath('members.1.user.id', $this->member->id)
            ->assertJsonPath('members.1.pool_limit.limit', null);
    }
}
