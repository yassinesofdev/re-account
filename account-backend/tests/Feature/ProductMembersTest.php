<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrgMember;
use App\Models\OrgMemberProduct;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Product roles live in the products (.project/plans/app-roles.md): RE-Account lists seat holders
 * for them and hands over the roles it held before the move.
 */
class ProductMembersTest extends TestCase
{
    use RefreshDatabase;

    private const H = ['X-Product-Secret' => 'product-secret', 'Accept' => 'application/json'];

    private Product $intel;

    private Organization $org;

    private User $owner;

    private User $agent;

    private User $noSeat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->intel = Product::factory()->create(['slug' => 're-intel']);
        $this->owner = User::factory()->create(['name' => 'Olivia']);
        $this->agent = User::factory()->create(['name' => 'Alex']);
        $this->noSeat = User::factory()->create(['name' => 'Nora']);
        $this->org = Organization::factory()->create(['created_by' => $this->owner->id]);
        foreach ([[$this->owner, 'owner'], [$this->agent, 'member'], [$this->noSeat, 'admin']] as [$u, $role]) {
            OrgMember::create(['org_id' => $this->org->id, 'user_id' => $u->id, 'role' => $role, 'joined_at' => now()]);
        }
        foreach ([$this->owner, $this->agent] as $u) {
            OrgMemberProduct::create(['org_id' => $this->org->id, 'user_id' => $u->id, 'product_id' => $this->intel->id]);
        }
    }

    public function test_lists_seat_holders_with_their_org_role(): void
    {
        foreach ([$this->org->id, $this->org->slug] as $ref) {
            $this->getJson("/api/product/orgs/{$ref}/members?product=re-intel", self::H)->assertOk()
                ->assertJsonPath('org.id', $this->org->id)
                ->assertJsonPath('members', [
                    ['user_id' => $this->owner->id, 'name' => 'Olivia', 'email' => $this->owner->email, 'org_role' => 'owner'],
                    ['user_id' => $this->agent->id, 'name' => 'Alex', 'email' => $this->agent->email, 'org_role' => 'member'],
                ]);
        }
    }

    public function test_needs_the_product_secret_and_a_known_org(): void
    {
        $this->getJson("/api/product/orgs/{$this->org->id}/members?product=re-intel", ['Accept' => 'application/json'])->assertStatus(401);
        $this->getJson("/api/product/orgs/{$this->org->id}/members?product=re-intel", ['X-Product-Secret' => 'nope', 'Accept' => 'application/json'])->assertStatus(401);
        $this->getJson('/api/product/orgs/no-such-org/members?product=re-intel', self::H)->assertNotFound();
        $this->getJson('/api/product/legacy-roles?product=re-intel', ['Accept' => 'application/json'])->assertStatus(401);
    }

    public function test_migration_copies_product_roles_before_dropping_them(): void
    {
        // Back to before the move: the role columns exist again and hold roles.
        // Only that migration (newer ones must not shift a --step count).
        $this->artisan('migrate:rollback', ['--path' => 'database/migrations/2026_11_29_000001_move_product_roles_to_products.php'])->assertSuccessful();
        $this->assertTrue(Schema::hasColumn('org_member_products', 'role'));
        DB::table('org_member_products')->where('user_id', $this->owner->id)->update(['role' => 'manager']);
        DB::table('org_member_products')->where('user_id', $this->agent->id)->update(['role' => 'agent']);

        $this->artisan('migrate')->assertSuccessful();
        $this->assertFalse(Schema::hasColumn('org_member_products', 'role'));
        $this->assertFalse(Schema::hasColumn('products', 'roles'));
        $this->assertFalse(Schema::hasColumn('org_invite_products', 'role'));

        $this->getJson('/api/product/legacy-roles?product=re-intel', self::H)->assertOk()
            ->assertJsonCount(2, 'roles')
            ->assertJsonFragment(['org_id' => $this->org->id, 'user_id' => $this->owner->id, 'role' => 'manager'])
            ->assertJsonFragment(['org_id' => $this->org->id, 'user_id' => $this->agent->id, 'role' => 'agent']);
    }
}
