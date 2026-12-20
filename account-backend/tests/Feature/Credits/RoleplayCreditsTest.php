<?php

namespace Tests\Feature\Credits;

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
use Tests\TestCase;

/** Roleplay AI + voice minutes count in credits (2026-12-20): meters `roleplay.ai` and `roleplay.voice` for re-roleplay. */
class RoleplayCreditsTest extends TestCase
{
    use RefreshDatabase;

    private const H = ['X-Product-Secret' => 'product-secret', 'Accept' => 'application/json'];

    private Product $roleplay;

    protected function setUp(): void
    {
        parent::setUp();
        Product::factory()->create(['slug' => 're-studio', 'name' => 'Studio']);
        $this->roleplay = Product::factory()->create(['slug' => 're-roleplay', 'name' => 'Roleplay']);
        app(Settings::class)->update(['credit_price' => 1, 'credits_per_price' => 100]);
    }

    private function usage(string $meter, array $usage, User $u, ?Organization $org = null, string $product = 're-roleplay')
    {
        return $this->postJson('/api/product/credits/usage', array_filter([
            'product' => $product, 'user_id' => $u->id, 'org_id' => $org?->id, 'meter' => $meter,
            'usage' => $usage, 'idempotency_key' => (string) Str::uuid(),
        ]), self::H);
    }

    private function orgOwnerWithSeat(int $included): array
    {
        $owner = User::factory()->create();
        $org = Organization::factory()->create(['created_by' => $owner->id]);
        OrgMember::create(['org_id' => $org->id, 'user_id' => $owner->id, 'role' => 'owner', 'joined_at' => now()]);
        $plan = Plan::factory()->for($this->roleplay)->organization()->create(['included_credits' => $included]);
        Subscription::factory()->create(['subscribable_type' => Organization::class, 'subscribable_id' => $org->id, 'plan_id' => $plan->id, 'quantity' => 2]);
        OrgMemberProduct::firstOrCreate(['org_id' => $org->id, 'user_id' => $owner->id, 'product_id' => $this->roleplay->id]);

        return [$owner, $org];
    }

    public function test_default_meters_belong_to_roleplay(): void
    {
        $meters = app(Settings::class)->get('meters');
        $this->assertSame('re-roleplay', $meters['roleplay.ai']['product']);
        $this->assertSame('re-roleplay', $meters['roleplay.voice']['product']);
        $this->assertEquals($meters['studio.ai']['prices']['input_tokens'], $meters['roleplay.ai']['prices']['input_tokens']);
        $this->assertEquals($meters['studio.ai']['prices']['output_tokens'], $meters['roleplay.ai']['prices']['output_tokens']);
    }

    public function test_ai_and_voice_usage_are_charged_from_the_org_pool(): void
    {
        [$owner, $org] = $this->orgOwnerWithSeat(1000);

        // 100k in × $9/M + 20k out × $45/M = $1.80 = 180 credits.
        $this->usage('roleplay.ai', ['input_tokens' => 100_000, 'output_tokens' => 20_000], $owner, $org)
            ->assertCreated()->assertJson(['charged' => 180, 'context' => 'org']);
        // 600 s on ElevenLabs × $5000/M = $3.00 = 300 credits; 120 s Realtime × $15000/M = $1.80 = 180.
        $this->usage('roleplay.voice', ['elevenlabs_seconds' => 600], $owner, $org)->assertCreated()->assertJson(['charged' => 300]);
        $this->usage('roleplay.voice', ['realtime_seconds' => 120], $owner, $org)->assertCreated()->assertJson(['charged' => 180]);

        // The meters stay per product.
        $this->usage('roleplay.ai', ['input_tokens' => 1], $owner, $org, 're-studio')->assertStatus(422);
        $this->usage('studio.ai', ['input_tokens' => 1], $owner, $org)->assertStatus(422);
    }

    public function test_migration_adds_both_meters_to_saved_meters_once(): void
    {
        $migration = require database_path('migrations/2026_12_20_000001_add_roleplay_meters.php');
        $edited = ['ai.answer' => ['label' => 'Answer', 'product' => 're-intel', 'prices' => ['input_tokens' => 1]]];
        Setting::updateOrCreate(['key' => 'meters'], ['value' => $edited]);

        $migration->up();
        $saved = Setting::find('meters')->value;
        $this->assertSame($edited['ai.answer'], $saved['ai.answer'], 'admin edits kept');
        $this->assertSame('Roleplay AI', $saved['roleplay.ai']['label']);
        $this->assertSame('Roleplay voice calls', $saved['roleplay.voice']['label']);

        $saved['roleplay.ai']['prices'] = ['input_tokens' => 3];
        DB::table('settings')->where('key', 'meters')->update(['value' => json_encode($saved)]);
        $migration->up();
        $this->assertSame(['input_tokens' => 3], Setting::find('meters')->value['roleplay.ai']['prices']);
    }
}
