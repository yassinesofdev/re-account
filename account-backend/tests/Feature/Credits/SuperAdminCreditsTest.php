<?php

namespace Tests\Feature\Credits;

use App\Models\CreditLedgerEntry;
use App\Models\CreditUsageReport;
use App\Models\CreditWallet;
use App\Models\OrgMember;
use App\Models\Organization;
use App\Models\Product;
use App\Models\User;
use App\Services\LoginSessionService;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Super admins own the platform (owner 2026-12-03): always allowed to ask, never charged (usage is
 * still recorded), no balance shown, and every product opens without a plan or seat.
 */
class SuperAdminCreditsTest extends TestCase
{
    use RefreshDatabase;

    private const H = ['X-Product-Secret' => 'product-secret', 'Accept' => 'application/json'];

    private Product $product;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->product = Product::factory()->create(['slug' => 're-intel', 'redirect_url' => 'http://app.test/intelligence/auth/callback']);
        app(Settings::class)->update([
            'credits_enforced' => true, 'credit_price' => 1, 'credits_per_price' => 100,
            'meters' => ['ai.answer' => ['label' => 'AI answer', 'product' => 're-intel', 'prices' => ['input_tokens' => 10]]],
        ]);
        $this->admin = User::factory()->create(['is_super_admin' => true]);
    }

    private function usage(?Organization $org, string $key)
    {
        return $this->postJson('/api/product/credits/usage', array_filter([
            'product' => 're-intel', 'user_id' => $this->admin->id, 'org_id' => $org?->id, 'meter' => 'ai.answer',
            'usage' => ['input_tokens' => 1_000_000], 'idempotency_key' => $key,
        ]), self::H);
    }

    public function test_super_admins_can_always_ask_and_see_no_balance(): void
    {
        $this->getJson("/api/product/credits/balance?product=re-intel&user_id={$this->admin->id}", self::H)->assertOk()
            ->assertJson(['can_ask' => true, 'balance' => null, 'unlimited' => true]);

        // A normal user with no credits can't, under enforcement.
        $user = User::factory()->create();
        $this->getJson("/api/product/credits/balance?product=re-intel&user_id={$user->id}", self::H)->assertOk()
            ->assertJson(['can_ask' => false, 'unlimited' => false]);
    }

    public function test_usage_is_recorded_but_never_charged_personal_or_org(): void
    {
        $this->usage(null, 'k1')->assertCreated()->assertJson(['charged' => 0, 'can_ask' => true]);
        $this->usage(null, 'k1')->assertOk()->assertJson(['duplicate' => true, 'charged' => 0]);

        $org = Organization::factory()->create(['created_by' => $this->admin->id]);
        OrgMember::create(['org_id' => $org->id, 'user_id' => $this->admin->id, 'role' => 'owner', 'joined_at' => now()]);
        $this->usage($org, 'k2')->assertCreated()->assertJson(['charged' => 0, 'can_ask' => true]);

        $this->assertSame(2, CreditUsageReport::where('user_id', $this->admin->id)->count());
        $this->assertEquals(1000, (float) CreditUsageReport::where('idempotency_key', 'k1')->value('credits'), 'priced for analytics');
        $this->assertSame(0, CreditLedgerEntry::where('type', 'usage')->count());
        foreach (CreditWallet::all() as $w) {
            $this->assertEquals(0, $w->total(), "wallet {$w->kind} untouched");
        }
    }

    public function test_super_admins_open_org_places_without_a_seat(): void
    {
        $org = Organization::factory()->create(['created_by' => $this->admin->id, 'slug' => 'acme']);
        OrgMember::create(['org_id' => $org->id, 'user_id' => $this->admin->id, 'role' => 'owner', 'joined_at' => now()]);
        app(LoginSessionService::class)->start($this->admin, request());
        Sanctum::actingAs($this->admin);

        $handoff = $this->getJson('/api/auth/handoff?product=re-intel&redirect='.urlencode('http://app.test/intelligence/auth/callback'))->json('handoff_session');
        $this->getJson('/api/auth/handoff/places?handoff_session='.urlencode($handoff))->assertOk()
            ->assertJsonPath('places.1.available', true)->assertJsonPath('places.1.reason', null);
        $this->postJson('/api/auth/handoff/complete', ['handoff_session' => $handoff, 'org_id' => $org->id])->assertOk();
        $this->postJson('/api/auth/handoff/complete', ['handoff_session' => $handoff])->assertOk();
    }
}
