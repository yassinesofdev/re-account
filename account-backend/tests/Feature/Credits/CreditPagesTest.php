<?php

namespace Tests\Feature\Credits;

use App\Mail\CreditAlertMail;
use App\Mail\CreditRequestMail;
use App\Models\Organization;
use App\Models\OrgMember;
use App\Models\OrgMemberProduct;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Credits\CreditService;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Org credits page, profile credits card, and "Request credits" emails. */
class CreditPagesTest extends TestCase
{
    use RefreshDatabase;

    private const H = ['X-Product-Secret' => 'product-secret', 'Accept' => 'application/json'];

    private Product $product;

    private Organization $org;

    private User $owner;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-15 10:00:00');
        Mail::fake();
        $this->product = Product::factory()->create(['slug' => 're-intel', 'name' => 'RE Intel']);
        app(Settings::class)->update([
            'credit_period' => 'calendar',
            'meters' => ['ai.answer' => ['label' => 'AI answer', 'product' => 're-intel', 'prices' => ['output_tokens' => 50]]],
        ]);
        $this->owner = User::factory()->create(['name' => 'Olivia']);
        $this->admin = User::factory()->create(['name' => 'Adam']);
        $this->member = User::factory()->create(['name' => 'Mia']);
        $this->org = Organization::factory()->create(['created_by' => $this->owner->id]);
        foreach (['owner' => $this->owner, 'admin' => $this->admin, 'member' => $this->member] as $role => $u) {
            OrgMember::create(['org_id' => $this->org->id, 'user_id' => $u->id, 'role' => $role, 'joined_at' => now()]);
        }
        $plan = Plan::factory()->for($this->product)->organization()->create(['credits_per_seat' => 100]);
        Subscription::factory()->create(['subscribable_type' => Organization::class, 'subscribable_id' => $this->org->id, 'plan_id' => $plan->id, 'quantity' => 4]);
        OrgMemberProduct::create(['org_id' => $this->org->id, 'user_id' => $this->member->id, 'product_id' => $this->product->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function spend(User $u, ?Organization $org, int $outputTokens, string $key): void
    {
        $this->postJson('/api/product/credits/usage', array_filter([
            'product' => 're-intel', 'user_id' => $u->id, 'org_id' => $org?->id, 'meter' => 'ai.answer',
            'usage' => ['output_tokens' => $outputTokens], 'idempotency_key' => $key,
        ]), self::H)->assertCreated();
    }

    public function test_owner_sees_pool_seats_usage_and_history(): void
    {
        $this->spend($this->member, $this->org, 4000, 'a'); // 20 credits from Mia's seat
        $this->spend($this->member, $this->org, 2000, 'b'); // 10 more

        Sanctum::actingAs($this->owner);
        $res = $this->getJson("/api/orgs/{$this->org->slug}/credits")->assertOk()
            ->assertJson([
                'view' => 'manager', 'period' => '2026-11', 'resets_at' => '2026-12-01T00:00:00.000000Z',
                'seat_credits_mode' => 'per_seat', 'seat_credits_count' => 'seats_bought',
                // 4 bought, 2 assigned (owner + Mia): 2 × 100 to the pool.
                'pool' => ['balance' => 200],
                'plans' => [['seats_bought' => 4, 'seats_assigned' => 2, 'credits_per_seat' => 100]],
                'usage_by_member' => [['user' => ['name' => 'Mia'], 'credits' => 30, 'count' => 2]],
                'usage_by_product' => [['product' => ['name' => 'RE Intel'], 'credits' => 30]],
            ]);
        $this->assertSame('usage', $res->json('history.0.type'));
        $this->assertSame('Mia', $res->json('history.0.user'));
        $this->assertEquals(370, $res->json('balance')); // pool 200 + owner 100 + Mia 70

        Sanctum::actingAs($this->admin);
        $this->getJson("/api/orgs/{$this->org->slug}/credits")->assertOk()->assertJsonPath('view', 'manager');
    }

    public function test_member_sees_only_their_own_balance(): void
    {
        Sanctum::actingAs($this->member);
        $res = $this->getJson("/api/orgs/{$this->org->slug}/credits")->assertOk()
            ->assertJson(['view' => 'member', 'balance' => 300, 'can_ask' => true]) // seat 100 + pool 200 (no limit)
            ->assertJsonMissingPath('pool_balance')->assertJsonMissingPath('seat_balance');
        $this->assertSame([], $res->json('history'));
        $this->assertNull($res->json('usage_by_member'));
        $this->assertNull($res->json('members'));

        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/orgs/{$this->org->slug}/credits")->assertForbidden();
    }

    public function test_profile_credits_for_solo_users(): void
    {
        $user = User::factory()->create();
        $plan = Plan::factory()->for($this->product)->create(['included_credits' => 50]);
        Subscription::factory()->create(['subscribable_type' => User::class, 'subscribable_id' => $user->id, 'plan_id' => $plan->id]);
        $this->spend($user, null, 2000, 'p1');

        Sanctum::actingAs($user);
        $this->getJson('/api/profile/credits')->assertOk()
            ->assertJson(['balance' => 40, 'context' => 'personal', 'resets_at' => '2026-12-01T00:00:00.000000Z', 'history' => [['type' => 'usage'], ['type' => 'grant']]]);
    }

    public function test_request_credits_emails_owners_and_admins_once_a_day(): void
    {
        $body = ['product' => 're-intel', 'user_id' => $this->member->id, 'org_id' => $this->org->id];
        $this->postJson('/api/product/credits/request', $body, self::H)->assertStatus(202)->assertJson(['sent' => 2]);
        Mail::assertSent(CreditRequestMail::class, 2);
        Mail::assertSent(CreditRequestMail::class, fn ($m) => $m->hasTo($this->owner->email) && str_contains($m->creditsUrl, "/orgs/{$this->org->slug}/credits"));
        Mail::assertNotSent(CreditRequestMail::class, fn ($m) => $m->hasTo($this->member->email));

        $this->postJson('/api/product/credits/request', $body, self::H)->assertStatus(429)->assertJson(['code' => 'rate_limited']);
        Mail::assertSent(CreditRequestMail::class, 2);

        // The limit is a setting.
        app(Settings::class)->update(['credit_requests_per_day' => 2]);
        $this->postJson('/api/product/credits/request', $body, self::H)->assertStatus(202);
    }

    public function test_request_credits_needs_the_secret_an_org_and_membership(): void
    {
        $this->postJson('/api/product/credits/request', ['product' => 're-intel', 'user_id' => $this->member->id, 'org_id' => $this->org->id], ['Accept' => 'application/json'])->assertStatus(401);
        $this->postJson('/api/product/credits/request', ['product' => 're-intel', 'user_id' => $this->member->id], self::H)->assertStatus(422)->assertJson(['code' => 'no_org']);
        $outsider = User::factory()->create();
        $this->postJson('/api/product/credits/request', ['product' => 're-intel', 'user_id' => $outsider->id, 'org_id' => $this->org->id], self::H)->assertStatus(422)->assertJson(['code' => 'not_org_member']);
        Mail::assertNothingSent();
    }

    public function test_the_mail_renders(): void
    {
        $html = (new CreditRequestMail($this->org, $this->member, $this->owner, ['balance' => -2.5, 'resets_at' => '2026-12-01T00:00:00Z']))->render();
        $this->assertStringContainsString('Mia', $html);
        $this->assertStringContainsString('Dec 1, 2026', $html);
    }

    public function test_member_view_holds_only_that_members_data(): void
    {
        $other = User::factory()->create(['name' => 'Otto']);
        OrgMember::create(['org_id' => $this->org->id, 'user_id' => $other->id, 'role' => 'member', 'joined_at' => now()]);
        $this->spend($this->member, $this->org, 4000, 'mine-1'); // 20
        $this->spend($this->member, $this->org, 2000, 'mine-2'); // 10
        $this->spend($other, $this->org, 6000, 'other-1');       // 30 (someone else)

        Sanctum::actingAs($this->member);
        $res = $this->getJson("/api/orgs/{$this->org->slug}/credits")->assertOk()
            ->assertJson(['view' => 'member', 'used_this_period' => 30, 'pool_limit' => ['limit' => null]]);

        // Only Mia's two usage rows, without balances of shared wallets or other people's names.
        $this->assertCount(2, $res->json('history'));
        foreach ($res->json('history') as $row) {
            $this->assertSame('usage', $row['type']);
            $this->assertNull($row['balance_after']);
            $this->assertNull($row['user']);
        }
        $this->assertEquals(30, collect($res->json('analytics.daily'))->sum('credits'));
        $this->assertEquals(30, collect($res->json('analytics.monthly'))->last()['credits']);
        foreach (['members', 'seats', 'pool', 'pool_balance', 'seat_balance', 'usage_by_member', 'usage_by_product', 'plans', 'settings'] as $key) {
            $this->assertNull($res->json($key), $key);
        }
        $this->assertStringNotContainsString('Otto', $res->getContent());
    }

    public function test_profile_has_analytics_and_its_own_alert_settings(): void
    {
        $user = User::factory()->create();
        $plan = Plan::factory()->for($this->product)->create(['included_credits' => 100]);
        Subscription::factory()->create(['subscribable_type' => User::class, 'subscribable_id' => $user->id, 'plan_id' => $plan->id]);
        $this->spend($user, null, 2000, 's1'); // 10

        Sanctum::actingAs($user);
        $this->getJson('/api/profile/credits')->assertOk()
            ->assertJsonPath('settings', ['alert_thresholds' => [80, 100], 'alert_thresholds_custom' => false])
            ->assertJsonPath('analytics.monthly.5.credits', 10);

        $this->putJson('/api/profile/credits/settings', ['alert_thresholds' => [100, 50, 50]])->assertOk()
            ->assertJsonPath('settings', ['alert_thresholds' => [50, 100], 'alert_thresholds_custom' => true]);
        $this->putJson('/api/profile/credits/settings', ['alert_thresholds' => [0]])->assertStatus(422);
        $this->putJson('/api/profile/credits/settings', ['alert_thresholds' => null])->assertOk()
            ->assertJsonPath('settings.alert_thresholds_custom', false);
    }

    public function test_solo_alerts_use_the_users_own_thresholds(): void
    {
        $user = User::factory()->create();
        $plan = Plan::factory()->for($this->product)->create(['included_credits' => 100]);
        Subscription::factory()->create(['subscribable_type' => User::class, 'subscribable_id' => $user->id, 'plan_id' => $plan->id]);
        app(CreditService::class)->updateUserSettings($user, [50]);

        $this->spend($user, null, 12000, 'big'); // 60 of 100 → 60%: past the user's 50, under the default 80
        Mail::assertSent(CreditAlertMail::class, fn ($m) => $m->hasTo($user->email) && $m->threshold === 50);

        // An empty list means no alerts for this user.
        $quiet = User::factory()->create();
        Subscription::factory()->create(['subscribable_type' => User::class, 'subscribable_id' => $quiet->id, 'plan_id' => $plan->id]);
        app(CreditService::class)->updateUserSettings($quiet, []);
        $this->spend($quiet, null, 20000, 'all');
        Mail::assertNotSent(CreditAlertMail::class, fn ($m) => $m->hasTo($quiet->email));
    }
}
