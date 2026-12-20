<?php

namespace Tests\Feature\Credits;

use App\Models\CreditLedgerEntry;
use App\Models\CreditUsageReport;
use App\Models\Organization;
use App\Models\OrgMember;
use App\Models\OrgMemberProduct;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Studio AI usage counts in credits (owner 2026-12-04): meter `studio.ai` for re-studio. */
class StudioCreditsTest extends TestCase
{
    use RefreshDatabase;

    private const H = ['X-Product-Secret' => 'product-secret', 'Accept' => 'application/json'];

    private Product $intel;

    private Product $studio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->intel = Product::factory()->create(['slug' => 're-intel', 'name' => 'RE Intel']);
        $this->studio = Product::factory()->create(['slug' => 're-studio', 'name' => 'Studio']);
        app(Settings::class)->update(['credit_price' => 1, 'credits_per_price' => 100]);
    }

    private function usage(string $product, string $meter, User $u, ?Organization $org = null)
    {
        return $this->postJson('/api/product/credits/usage', array_filter([
            'product' => $product, 'user_id' => $u->id, 'org_id' => $org?->id, 'meter' => $meter,
            'usage' => ['input_tokens' => 100_000, 'output_tokens' => 20_000], 'idempotency_key' => (string) Str::uuid(),
        ]), self::H);
    }

    private function solo(int $included): User
    {
        $user = User::factory()->create();
        $plan = Plan::factory()->for($this->intel)->create(['included_credits' => $included]);
        Subscription::factory()->create(['subscribable_type' => User::class, 'subscribable_id' => $user->id, 'plan_id' => $plan->id]);

        return $user;
    }

    public function test_default_meter_is_priced_like_ai_answer(): void
    {
        $meters = app(Settings::class)->get('meters');
        $this->assertSame('Studio AI', $meters['studio.ai']['label']);
        $this->assertSame('re-studio', $meters['studio.ai']['product']);
        $this->assertEquals($meters['ai.answer']['prices'], $meters['studio.ai']['prices']);
    }

    public function test_studio_usage_is_charged_and_listed_with_its_product(): void
    {
        $u = $this->solo(1000);
        // 100k in × $9/M + 20k out × $45/M = $0.90 + $0.90 = $1.80 = 180 credits.
        $this->usage('re-studio', 'studio.ai', $u)->assertCreated()->assertJson(['charged' => 180, 'balance' => 820]);
        $this->usage('re-intel', 'ai.answer', $u)->assertCreated()->assertJson(['charged' => 180, 'balance' => 640]);

        // The meters stay per product.
        $this->usage('re-intel', 'studio.ai', $u)->assertStatus(422);
        $this->usage('re-studio', 'ai.answer', $u)->assertStatus(422);

        $this->getJson("/api/product/credits/balance?product=re-studio&user_id={$u->id}", self::H)->assertOk()
            ->assertJson(['can_ask' => true, 'balance' => 640, 'unlimited' => false]);

        Sanctum::actingAs($u);
        $history = collect($this->getJson('/api/profile/credits')->assertOk()->json('history'))->where('type', 'usage');
        $this->assertEqualsCanonicalizing(['Studio', 'RE Intel'], $history->pluck('product')->all());

        // Admin → Credits → Balances ledger: product + meter label per line.
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));
        $ledger = collect($this->getJson("/api/admin/credits/users/{$u->id}")->assertOk()->json('ledger'))->where('type', 'usage');
        $this->assertEqualsCanonicalizing(['Studio AI', 'AI answer'], $ledger->pluck('meter_label')->all());
        $this->assertEqualsCanonicalizing(['re-studio', 're-intel'], $ledger->pluck('product.slug')->all());
    }

    public function test_org_member_with_a_studio_seat_uses_the_pool(): void
    {
        $owner = User::factory()->create();
        $org = Organization::factory()->create(['created_by' => $owner->id]);
        OrgMember::create(['org_id' => $org->id, 'user_id' => $owner->id, 'role' => 'owner', 'joined_at' => now()]);
        $plan = Plan::factory()->for($this->studio)->organization()->create(['included_credits' => 500]);
        Subscription::factory()->create(['subscribable_type' => Organization::class, 'subscribable_id' => $org->id, 'plan_id' => $plan->id, 'quantity' => 2]);
        OrgMemberProduct::firstOrCreate(['org_id' => $org->id, 'user_id' => $owner->id, 'product_id' => $this->studio->id]);

        $this->getJson("/api/product/credits/balance?product=re-studio&user_id={$owner->id}&org_id={$org->id}", self::H)->assertOk()
            ->assertJson(['can_ask' => true, 'context' => 'org']);
        $this->usage('re-studio', 'studio.ai', $owner, $org)->assertCreated()->assertJson(['charged' => 180]);
    }

    public function test_super_admins_stay_unlimited_and_never_charged_in_studio(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);
        app(Settings::class)->update(['credits_enforced' => true]);

        $this->getJson("/api/product/credits/balance?product=re-studio&user_id={$admin->id}", self::H)->assertOk()
            ->assertJson(['can_ask' => true, 'balance' => null, 'unlimited' => true]);
        $this->usage('re-studio', 'studio.ai', $admin)->assertCreated()->assertJson(['charged' => 0, 'can_ask' => true]);
        $this->assertSame(1, CreditUsageReport::where('user_id', $admin->id)->count());
        $this->assertSame(0, CreditLedgerEntry::where('type', 'usage')->count());
    }

    public function test_migration_adds_the_meter_to_saved_meters_once(): void
    {
        $migration = require database_path('migrations/2026_12_04_000001_add_studio_ai_meter.php');
        $edited = ['ai.answer' => ['label' => 'Answer', 'product' => 're-intel', 'prices' => ['input_tokens' => 1]]];
        Setting::updateOrCreate(['key' => 'meters'], ['value' => $edited]);

        $migration->up();
        $saved = Setting::find('meters')->value;
        $this->assertSame($edited['ai.answer'], $saved['ai.answer'], 'admin edits kept');
        $this->assertSame('Studio AI', $saved['studio.ai']['label']);

        // An existing (edited) studio.ai is never overwritten.
        $saved['studio.ai']['prices'] = ['input_tokens' => 3];
        DB::table('settings')->where('key', 'meters')->update(['value' => json_encode($saved)]);
        $migration->up();
        $this->assertSame(['input_tokens' => 3], Setting::find('meters')->value['studio.ai']['prices']);
    }
}
