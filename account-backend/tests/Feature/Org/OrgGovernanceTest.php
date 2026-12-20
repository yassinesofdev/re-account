<?php

namespace Tests\Feature\Org;

use App\Models\AdminAuditLog;
use App\Models\Organization;
use App\Models\OrgMember;
use App\Models\Product;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Owner 2026-12-03: org deletion off by default, suspended orgs read-only, customer org changes audited. */
class OrgGovernanceTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $admin;

    private User $member;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->owner = User::factory()->create();
        $this->admin = User::factory()->create();
        $this->member = User::factory()->create();
        $this->org = Organization::factory()->create(['created_by' => $this->owner->id]);
        foreach ([[$this->owner, 'owner'], [$this->admin, 'admin'], [$this->member, 'member']] as [$u, $role]) {
            OrgMember::create(['org_id' => $this->org->id, 'user_id' => $u->id, 'role' => $role, 'joined_at' => now()]);
        }
    }

    public function test_org_deletion_is_off_by_default(): void
    {
        Sanctum::actingAs($this->owner);
        $this->getJson("/api/orgs/{$this->org->slug}")->assertOk()->assertJsonPath('permissions.delete', false);
        $this->deleteJson("/api/orgs/{$this->org->slug}")->assertForbidden()
            ->assertJsonPath('message', 'Deleting organizations is turned off for now. Contact support if you need an organization removed.');
        $this->assertNotNull($this->org->fresh());

        app(Settings::class)->update(['org_deletion_enabled' => true]);
        $this->getJson("/api/orgs/{$this->org->slug}")->assertJsonPath('permissions.delete', true);
    }

    public function test_suspended_org_is_read_only(): void
    {
        $this->org->forceFill(['suspended_at' => now()])->save();
        $base = "/api/orgs/{$this->org->slug}";

        Sanctum::actingAs($this->owner);
        $this->getJson($base)->assertOk()
            ->assertJsonPath('permissions.suspended', true)
            ->assertJsonPath('permissions.update', false)
            ->assertJsonPath('permissions.manage_billing', false)
            ->assertJsonPath('permissions.view', true);
        $this->getJson("{$base}/members")->assertOk();
        $this->getJson("{$base}/invites")->assertOk();

        $this->putJson($base, ['name' => 'New'])->assertForbidden()->assertJsonPath('code', 'org_suspended');
        $this->postJson("{$base}/invites", ['email' => 'x@y.ae', 'role' => 'member', 'products' => []])->assertForbidden()->assertJsonPath('code', 'org_suspended');
        $this->deleteJson("{$base}/members/{$this->member->id}")->assertForbidden()->assertJsonPath('code', 'org_suspended');
        $this->putJson("{$base}/credits/settings", ['member_limit' => 5])->assertForbidden()->assertJsonPath('code', 'org_suspended');
        // The billing portal stays open so an owner can pay what's outstanding (here: no billing account yet, not 403).
        $this->postJson("{$base}/billing/portal")->assertStatus(409)->assertJsonPath('code', 'no_billing_account');

        // Members can still leave.
        Sanctum::actingAs($this->member);
        $this->postJson("{$base}/leave")->assertOk();
    }

    public function test_customer_org_changes_are_audited(): void
    {
        $product = Product::factory()->create(['slug' => 're-intel']);
        $base = "/api/orgs/{$this->org->slug}";
        Sanctum::actingAs($this->owner);

        $this->putJson($base, ['name' => 'Renamed Realty'])->assertOk();
        $this->putJson("{$base}/members/{$this->member->id}/role", ['role' => 'admin'])->assertOk();
        $this->postJson("{$base}/invites", ['email' => 'new@x.ae', 'role' => 'member', 'products' => []])->assertCreated();
        $invite = $this->org->invites()->first();
        $this->deleteJson("{$base}/invites/{$invite->id}")->assertOk();
        $this->deleteJson("{$base}/members/{$this->admin->id}")->assertOk();

        $rows = AdminAuditLog::where('source', 'customer')->orderBy('id')->get();
        $this->assertSame(
            ['org.settings_updated', 'org.member_role_changed', 'org.invite_sent', 'org.invite_revoked', 'org.member_removed'],
            $rows->pluck('action')->all(),
        );
        $this->assertSame(['name' => 'Renamed Realty'], $rows[0]->after);
        $this->assertSame($this->owner->id, $rows[0]->actor_id);
        $this->assertSame($this->org->id, $rows[0]->target_id);

        // Admin → Audit filters on the source.
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));
        $this->getJson('/api/admin/audit?source=customer')->assertOk()->assertJsonCount(5, 'data')
            ->assertJsonPath('data.0.source', 'customer')->assertJsonPath('data.0.target_label', 'Renamed Realty');
        $this->getJson('/api/admin/audit?source=admin')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/admin/audit?action=org.')->assertOk()->assertJsonCount(5, 'data');
    }
}
