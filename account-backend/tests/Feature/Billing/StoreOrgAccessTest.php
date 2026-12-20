<?php

namespace Tests\Feature\Billing;

use App\Models\Organization;
use App\Models\OrgMember;
use App\Models\OrgMemberProduct;
use App\Models\Product;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

/**
 * Personal dashboard + org overview (owner 2026-12-04): a product the user has through an
 * org shows "Open in <org>" on that org's own host; each org lists the user's products there.
 */
class StoreOrgAccessTest extends BillingTestCase
{
    private User $user;

    private Product $studio;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->studio = Product::factory()->create([
            'slug' => 're-studio', 'name' => 'Studio',
            'description' => 'Make videos from DLD data: data reels and map explainers.',
            'redirect_url' => 'http://app.example.test/studio/auth/callback',
            'tenant_redirect_url' => 'http://{tenant}.example.test/studio/auth/callback',
        ]);
        $this->org = Organization::factory()->create(['name' => 'Demo Realty', 'slug' => 'demo-realty', 'created_by' => $this->user->id]);
        OrgMember::create(['org_id' => $this->org->id, 'user_id' => $this->user->id, 'role' => 'member', 'joined_at' => now()]);
        OrgMemberProduct::create(['org_id' => $this->org->id, 'user_id' => $this->user->id, 'product_id' => $this->studio->id]);
        Sanctum::actingAs($this->user);
    }

    /** "Open" = RE-Account's product sign-in for that place (SSO launch, 2026-12-04). */
    private function launch(string $product, string $callback, string $place): string
    {
        return rtrim((string) config('app.frontend_url'), '/').'/auth?'.http_build_query(['product' => $product, 'redirect' => $callback, 'place' => $place]);
    }

    public function test_store_lists_org_access_on_the_org_host(): void
    {
        $res = $this->getJson('/api/store')->assertOk();
        $products = collect($res->json('products'))->keyBy('slug');

        $this->assertSame([[
            'org_id' => $this->org->id, 'org_name' => 'Demo Realty', 'org_slug' => 'demo-realty',
            'app_url' => $this->launch('re-studio', 'http://demo-realty.example.test/studio/auth/callback', $this->org->id),
        ]], $products['re-studio']['org_access']);
        $this->assertSame('Make videos from DLD data: data reels and map explainers.', $products['re-studio']['description']);
        $this->assertSame([], $products['re-intel']['org_access']); // no seat for it

        $res->assertJsonPath('organizations.0.name', 'Demo Realty')
            ->assertJsonPath('organizations.0.suspended', false)
            ->assertJsonPath('organizations.0.products.0.slug', 're-studio')
            ->assertJsonPath('organizations.0.products.0.app_url', $this->launch('re-studio', 'http://demo-realty.example.test/studio/auth/callback', $this->org->id));
        $this->assertCount(1, $res->json('organizations.0.products'));
    }

    public function test_a_product_without_tenant_template_opens_on_its_base_address(): void
    {
        $this->product->forceFill(['redirect_url' => 'http://app.example.test/intelligence/auth/callback', 'tenant_redirect_url' => null])->save();
        OrgMemberProduct::create(['org_id' => $this->org->id, 'user_id' => $this->user->id, 'product_id' => $this->product->id]);

        $products = collect($this->getJson('/api/store')->json('products'))->keyBy('slug');
        $this->assertSame($this->launch('re-intel', 'http://app.example.test/intelligence/auth/callback', $this->org->id), $products['re-intel']['org_access'][0]['app_url']);
    }

    public function test_suspended_org_opens_nothing(): void
    {
        $this->org->forceFill(['suspended_at' => now()])->save();

        $res = $this->getJson('/api/store')->assertOk();
        $res->assertJsonPath('organizations.0.suspended', true)->assertJsonPath('organizations.0.products', []);
        $this->assertSame([], collect($res->json('products'))->firstWhere('slug', 're-studio')['org_access']);

        $this->getJson('/api/orgs/demo-realty')->assertOk()->assertJsonPath('my_products', []);
    }

    public function test_org_overview_lists_my_products_with_open_links(): void
    {
        $this->getJson('/api/orgs/demo-realty')->assertOk()
            ->assertJsonPath('my_products.0.name', 'Studio')
            ->assertJsonPath('my_products.0.app_url', $this->launch('re-studio', 'http://demo-realty.example.test/studio/auth/callback', $this->org->id))
            ->assertJsonCount(1, 'my_products');

        // Another member without a seat sees none.
        $other = User::factory()->create();
        OrgMember::create(['org_id' => $this->org->id, 'user_id' => $other->id, 'role' => 'member', 'joined_at' => now()]);
        Sanctum::actingAs($other);
        $this->getJson('/api/orgs/demo-realty')->assertOk()->assertJsonPath('my_products', []);
    }

    public function test_inactive_products_are_left_out(): void
    {
        $this->studio->forceFill(['is_active' => false])->save();

        $this->getJson('/api/orgs/demo-realty')->assertOk()->assertJsonPath('my_products', []);
    }
}
