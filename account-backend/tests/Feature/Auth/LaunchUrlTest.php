<?php

namespace Tests\Feature\Auth;

use App\Models\OrgMember;
use App\Models\OrgMemberProduct;
use App\Models\Organization;
use App\Models\Product;
use App\Models\User;
use App\Services\LoginSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** "Open" / "Open in <org>" = SSO launch through RE-Account's product sign-in (2026-12-04). */
class LaunchUrlTest extends TestCase
{
    use RefreshDatabase;

    private Product $studio;

    private Organization $org;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->studio = Product::factory()->create([
            'slug' => 're-studio', 'redirect_url' => 'http://app.example.test/studio/auth/callback',
            'tenant_redirect_url' => 'http://{tenant}.example.test/studio/auth/callback',
        ]);
        $this->user = User::factory()->create();
        $this->org = Organization::factory()->create(['slug' => 'acme', 'created_by' => $this->user->id]);
        OrgMember::create(['org_id' => $this->org->id, 'user_id' => $this->user->id, 'role' => 'owner', 'joined_at' => now()]);
        OrgMemberProduct::create(['org_id' => $this->org->id, 'user_id' => $this->user->id, 'product_id' => $this->studio->id]);
        app(LoginSessionService::class)->start($this->user, request());
        Sanctum::actingAs($this->user);
    }

    /** Follows a launch URL like the /auth page does: handoff → complete with its place. */
    private function launch(string $url)
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertStringStartsWith(rtrim((string) config('app.frontend_url'), '/').'/auth?', $url);
        $handoff = $this->getJson('/api/auth/handoff?'.http_build_query(['product' => $q['product'], 'redirect' => $q['redirect']]))
            ->assertOk()->json('handoff_session');

        return $this->postJson('/api/auth/handoff/complete', array_filter([
            'handoff_session' => $handoff, 'org_id' => $q['place'] === 'personal' ? null : $q['place'],
        ]));
    }

    public function test_open_in_org_lands_signed_in_on_the_org_host(): void
    {
        $url = $this->studio->launchUrl($this->org);
        $this->assertStringContainsString('place='.$this->org->id, $url);

        $res = $this->launch($url)->assertOk();
        $this->assertStringStartsWith('http://acme.example.test/studio/auth/callback?token=', $res->json('redirect_url'));
    }

    public function test_personal_open_lands_on_the_base_host(): void
    {
        $res = $this->launch($this->studio->launchUrl(null))->assertOk();
        $this->assertStringStartsWith('http://app.example.test/studio/auth/callback?token=', $res->json('redirect_url'));
    }

    public function test_access_is_still_checked(): void
    {
        OrgMemberProduct::where('user_id', $this->user->id)->delete();
        $this->launch($this->studio->launchUrl($this->org))->assertForbidden()->assertJsonPath('code', 'no_product_access');

        $this->org->forceFill(['suspended_at' => now()])->save();
        $this->launch($this->studio->launchUrl($this->org))->assertForbidden()->assertJsonPath('code', 'org_suspended');
    }

    public function test_store_and_org_page_use_launch_urls(): void
    {
        $this->getJson('/api/store')->assertOk()
            ->assertJsonPath('organizations.0.products.0.app_url', $this->studio->launchUrl($this->org));
        $this->getJson('/api/orgs/acme')->assertOk()
            ->assertJsonPath('my_products.0.app_url', $this->studio->launchUrl($this->org));
    }
}
