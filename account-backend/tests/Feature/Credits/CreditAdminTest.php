<?php

namespace Tests\Feature\Credits;

use App\Models\Organization;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Admin → Credits: settings, credits per plan, read-only wallets + ledger. */
class CreditAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_super_admin_is_forbidden(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/admin/credits/settings')->assertForbidden();
        $this->putJson('/api/admin/credits/settings', ['currency' => 'aed'])->assertForbidden();
    }

    public function test_reads_defaults_and_saves_settings(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));

        $this->getJson('/api/admin/credits/settings')->assertOk()
            ->assertJsonPath('settings.seat_credits_mode', 'per_seat')
            ->assertJsonPath('settings.credits_enforced', false)
            ->assertJson(['settings' => ['meters' => ['ai.answer' => ['label' => 'AI answer']]]]);

        $this->putJson('/api/admin/credits/settings', [
            'currency' => 'AED', 'credit_price' => 3.67, 'credits_per_price' => 1000,
            'seat_credits_mode' => 'pooled', 'purchased_credits_expiry_months' => 12,
            'ai_rate_per_minute' => 4, 'meters' => ['ai.answer' => ['label' => 'Answer', 'product' => 're-intel', 'prices' => ['input_tokens' => 1]]],
        ])->assertOk()
            ->assertJsonPath('settings.currency', 'aed')
            ->assertJsonPath('settings.credits_per_price', 1000)
            ->assertJsonPath('settings.seat_credits_mode', 'pooled')
            ->assertJsonPath('settings.purchased_credits_expiry_months', 12)
            ->assertJsonPath('settings.ai_rate_per_day', 100); // untouched → default

        $this->putJson('/api/admin/credits/settings', ['purchased_credits_expiry_months' => null])->assertOk()
            ->assertJsonPath('settings.purchased_credits_expiry_months', null);
    }

    public function test_rejects_bad_settings(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));
        $this->putJson('/api/admin/credits/settings', ['seat_credits_mode' => 'x', 'credit_price' => 0, 'currency' => 'dollars'])
            ->assertStatus(422)->assertJsonValidationErrors(['seat_credits_mode', 'credit_price', 'currency']);
        $this->putJson('/api/admin/credits/settings', ['meters' => ['ai.answer' => ['label' => 'A', 'prices' => ['input-tokens' => 1]]]])
            ->assertStatus(422)->assertJsonValidationErrors(['meters']);
    }

    public function test_currency_setting_is_what_billing_uses(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));
        $this->putJson('/api/admin/credits/settings', ['currency' => 'aed'])->assertOk();
        $this->assertSame('aed', app(Settings::class)->currency());
    }

    public function test_sets_credits_per_plan_and_shows_wallets(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));
        $product = Product::factory()->create(['slug' => 're-intel']);
        $plan = Plan::factory()->for($product)->create();

        $this->putJson("/api/admin/credits/plans/{$plan->id}", ['included_credits' => 500, 'credits_per_seat' => 300])->assertOk();
        $this->getJson('/api/admin/credits/plans')->assertOk()
            ->assertJsonPath('plans.0.included_credits', 500)->assertJsonPath('plans.0.credits_per_seat', 300);

        $user = User::factory()->create(['name' => 'Solo Sam']);
        Subscription::factory()->create(['subscribable_type' => User::class, 'subscribable_id' => $user->id, 'plan_id' => $plan->id]);
        $this->artisan('credits:grant');

        $this->getJson('/api/admin/credits/wallets?q=solo')->assertOk()
            ->assertJsonPath('data.0.kind', 'personal')->assertJsonPath('data.0.balance', 800)->assertJsonPath('data.0.user.name', 'Solo Sam');
        $this->getJson("/api/admin/credits/users/{$user->id}")->assertOk()
            ->assertJsonPath('ledger.0.type', 'grant')->assertJsonPath('ledger.0.amount', 800);

        $org = Organization::factory()->create();
        $this->getJson("/api/admin/credits/orgs/{$org->id}")->assertOk()->assertJsonPath('wallets', []);
    }
}
