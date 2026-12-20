<?php

namespace Tests\Feature\Auth;

use App\Models\OrgMember;
use App\Models\OrgMemberProduct;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\User;
use App\Services\LoginSessionService;
use App\Services\Places;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Studio-like products open in Personal only with a personal plan (2026-12-07): the picker says so. */
class PersonalRequiresPlanTest extends TestCase
{
    use RefreshDatabase;

    private Product $studio;

    private User $user;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->studio = Product::factory()->create([
            'slug' => 're-studio', 'personal_requires_plan' => true, 'secret_key' => Hash::make('s'),
            'redirect_url' => 'http://app.example.test/studio/auth/callback',
            'tenant_redirect_url' => 'http://{tenant}.example.test/studio/auth/callback',
        ]);
        $this->user = User::factory()->create();
        $this->org = Organization::factory()->create(['slug' => 'acme', 'created_by' => $this->user->id]);
        OrgMember::create(['org_id' => $this->org->id, 'user_id' => $this->user->id, 'role' => 'member', 'joined_at' => now()]);
        OrgMemberProduct::create(['org_id' => $this->org->id, 'user_id' => $this->user->id, 'product_id' => $this->studio->id]);
    }

    public function test_personal_is_unavailable_without_a_personal_plan(): void
    {
        $places = app(Places::class)->for($this->user, $this->studio);
        $this->assertSame([false, 'no_personal_plan'], [$places[0]['available'], $places[0]['reason']]);
        $this->assertTrue($places[1]['available']);

        // With an entitled personal plan it's available.
        $plan = Plan::factory()->for($this->studio)->create();
        Subscription::factory()->create(['subscribable_type' => User::class, 'subscribable_id' => $this->user->id, 'plan_id' => $plan->id, 'product_id' => $this->studio->id]);
        $this->assertTrue(app(Places::class)->for($this->user->fresh(), $this->studio)[0]['available']);
    }

    public function test_products_without_the_flag_and_super_admins_are_unchanged(): void
    {
        $intel = Product::factory()->create(['slug' => 're-intel']);
        $this->assertTrue(app(Places::class)->for($this->user, $intel)[0]['available']);

        $admin = User::factory()->create(['is_super_admin' => true]);
        $this->assertTrue(app(Places::class)->for($admin, $this->studio)[0]['available']);
    }

    public function test_switch_list_and_picker_show_it(): void
    {
        $sid = app(LoginSessionService::class)->start($this->user, request())->getKey();
        $this->postJson('/api/product/places', ['product' => 're-studio', 'sid' => $sid], ['X-Product-Secret' => 's'])->assertOk()
            ->assertJsonPath('places.0.reason', 'no_personal_plan');

        Sanctum::actingAs($this->user);
        $handoff = $this->getJson('/api/auth/handoff?product=re-studio&redirect='.urlencode('http://acme.example.test/studio/auth/callback'))->json('handoff_session');
        $this->getJson('/api/auth/handoff/places?handoff_session='.urlencode($handoff))->assertOk()
            ->assertJsonPath('selected', $this->org->id)
            ->assertJsonPath('places.0.available', false);
    }

    public function test_personal_stays_choosable_when_no_place_can_open_it(): void
    {
        OrgMemberProduct::where('user_id', $this->user->id)->delete();
        $places = app(Places::class)->for($this->user, $this->studio);
        $this->assertSame([true, 'no_personal_plan'], [$places[0]['available'], $places[0]['reason']]);
    }
}
