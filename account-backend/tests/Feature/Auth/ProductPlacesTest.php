<?php

namespace Tests\Feature\Auth;

use App\Models\OrgMember;
use App\Models\OrgMemberProduct;
use App\Models\Organization;
use App\Models\Product;
use App\Models\User;
use App\Services\LoginSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** product/places (Switch to… menu) and product/logout (log out everywhere), 2026-11-29. */
class ProductPlacesTest extends TestCase
{
    use RefreshDatabase;

    private const H = ['X-Product-Secret' => 'intel-secret'];

    public function test_places_and_logout_everywhere(): void
    {
        $intel = Product::factory()->create(['slug' => 're-intel', 'is_active' => true, 'secret_key' => Hash::make('intel-secret')]);
        $user = User::factory()->create();
        $a = Organization::factory()->create(['name' => 'Beta', 'created_by' => $user->id]);
        $b = Organization::factory()->create(['name' => 'Alpha', 'created_by' => $user->id]);
        foreach ([$a, $b] as $org) {
            OrgMember::create(['org_id' => $org->id, 'user_id' => $user->id, 'role' => 'owner', 'joined_at' => now()]);
        }
        OrgMemberProduct::create(['org_id' => $a->id, 'user_id' => $user->id, 'product_id' => $intel->id]);
        $sid = app(LoginSessionService::class)->start($user, request())->getKey();

        $this->postJson('/api/product/places', ['product' => 're-intel', 'sid' => $sid], self::H)->assertOk()
            ->assertJsonPath('places.0.name', 'Personal')
            ->assertJsonPath('places.1.name', 'Alpha')
            ->assertJsonPath('places.1.reason', 'no_product_access')
            ->assertJsonPath('places.2.name', 'Beta')
            ->assertJsonPath('places.2.available', true);
        $this->postJson('/api/product/places', ['product' => 're-intel', 'sid' => $sid], ['X-Product-Secret' => 'no'])->assertUnauthorized();

        $this->postJson('/api/product/logout', ['product' => 're-intel', 'sid' => $sid], self::H)->assertOk();
        $this->postJson('/api/product/session-status', ['product' => 're-intel', 'sid' => $sid], self::H)->assertJson(['active' => false, 'reason' => 'logout']);
        $this->postJson('/api/product/places', ['product' => 're-intel', 'sid' => $sid], self::H)->assertUnauthorized()->assertJsonPath('code', 'session_ended');
    }

    public function test_super_admin_only_products_have_only_personal(): void
    {
        Product::factory()->create(['slug' => 're-data', 'is_active' => true, 'super_admin_only' => true, 'secret_key' => Hash::make('intel-secret')]);
        $user = User::factory()->create(['is_super_admin' => true]);
        $sid = app(LoginSessionService::class)->start($user, request())->getKey();

        $this->postJson('/api/product/places', ['product' => 're-data', 'sid' => $sid], self::H)->assertOk()
            ->assertJsonCount(1, 'places')->assertJsonPath('places.0.available', true);
    }
}
