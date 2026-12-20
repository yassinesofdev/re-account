<?php

namespace Tests\Feature\Billing;

use App\Models\Plan;
use App\Models\Product;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

/**
 * The account is not a plan (owner 2026-11-26): no plan at sign-up, and the
 * personal-context store lists every product with the user's personal plan.
 */
class StoreTest extends BillingTestCase
{
    public function test_sign_up_attaches_no_plan_even_through_a_product(): void
    {
        Mail::fake();

        // Even with an active free personal plan on the product.
        $this->assertTrue($this->personalFree->is_active);
        $user = app(AuthService::class)->register(['name' => 'New', 'email' => 'new@example.com', 'password' => 'password123'], $this->product);

        $this->assertNull($user->subscriptionFor($this->product));
        $this->assertSame(0, $user->subscriptions()->count());
    }

    public function test_migration_deactivates_free_personal_plans_only(): void
    {
        $migration = require database_path('migrations/2026_11_26_000001_deactivate_free_personal_plans.php');
        $migration->up();

        $this->assertFalse($this->personalFree->fresh()->is_active);
        $this->assertTrue($this->personalPro->fresh()->is_active);
        $this->assertTrue($this->teamFree->fresh()->is_active); // org free plan stays
        $this->assertDatabaseHas('plans', ['id' => $this->personalFree->id]); // archived, not deleted
    }

    public function test_store_lists_products_with_the_personal_subscription(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $other = Product::factory()->create(['slug' => 'roleplay', 'name' => 'Roleplay', 'redirect_url' => 'http://app.example.test/roleplay/auth/callback']);
        Product::factory()->create(['slug' => 're-data', 'name' => 'Data Admin', 'super_admin_only' => true]);
        Product::factory()->create(['slug' => 'old', 'name' => 'Old', 'is_active' => false]);
        $this->product->forceFill(['redirect_url' => 'http://app.example.test/intelligence/auth/callback'])->save();

        // No plan yet: every buyable product, nothing entitled.
        $res = $this->getJson('/api/store')->assertOk();
        $this->assertSame(['RE Intel', 'Roleplay'], array_column($res->json('products'), 'name'));
        $res->assertJsonPath('products.0.subscription', null)
            ->assertJsonPath('products.0.entitled', false)
            ->assertJsonPath('products.0.has_personal_plans', true)
            ->assertJsonPath('products.0.app_url', rtrim((string) config('app.frontend_url'), '/').'/auth?'.http_build_query(['product' => 're-intel', 'redirect' => 'http://app.example.test/intelligence/auth/callback', 'place' => 'personal']))
            ->assertJsonPath('products.1.has_personal_plans', false)
            ->assertJsonPath('products.1.app_url', rtrim((string) config('app.frontend_url'), '/').'/auth?'.http_build_query(['product' => 'roleplay', 'redirect' => 'http://app.example.test/roleplay/auth/callback', 'place' => 'personal']));

        // A paid personal plan: entitled, with its plan.
        $this->subscribePaid($user, $this->personalPro);
        $this->getJson('/api/store')->assertOk()
            ->assertJsonPath('products.0.entitled', true)
            ->assertJsonPath('products.0.subscription.plan.slug', 'personal-pro');

        $this->assertSame($other->id, $this->getJson('/api/store')->json('products.1.id'));
    }

    public function test_inactive_free_personal_plan_is_not_offered_or_used_as_fallback(): void
    {
        $this->personalFree->update(['is_active' => false]);
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $slugs = array_column($this->getJson('/api/plans?product=re-intel&scope=personal')->json('plans'), 'slug');
        $this->assertSame(['personal-pro'], $slugs);

        $this->putJson('/api/profile/subscription', ['plan_id' => $this->personalFree->id])->assertNotFound();
    }
}
