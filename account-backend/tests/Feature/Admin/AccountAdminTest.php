<?php

namespace Tests\Feature\Admin;

use App\Mail\EmailVerificationMail;
use App\Models\AdminAuditLog;
use App\Models\LoginSession;
use App\Models\Organization;
use App\Models\OrgMember;
use App\Models\Product;
use App\Models\User;
use App\Services\LoginSessionService;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Admin account actions (.project/plans/admin-accounts.md): suspend, sign out all, verification, detail. */
class AccountAdminTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = ['X-Product-Secret' => 'intel-secret'];

    private User $admin;

    private User $user;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Product::factory()->create(['slug' => 're-intel', 'is_active' => true, 'secret_key' => Hash::make('intel-secret'),
            'redirect_url' => 'http://app.test/intelligence/auth/callback']);
        $this->admin = User::factory()->create(['is_super_admin' => true]);
        $this->user = User::factory()->create(['password' => 'secret-pass']);
        $this->org = Organization::factory()->create(['created_by' => $this->user->id, 'name' => 'Acme']);
        OrgMember::create(['org_id' => $this->org->id, 'user_id' => $this->user->id, 'role' => 'owner', 'joined_at' => now()]);
    }

    private function asAdmin(): self
    {
        // Leave any browser session a previous login() left behind.
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        Sanctum::actingAs($this->admin);

        return $this;
    }

    private function sid(): string
    {
        return app(LoginSessionService::class)->start($this->user, request())->getKey();
    }

    private function sidStatus(string $sid, ?string $orgId = null)
    {
        return $this->postJson('/api/product/session-status', array_filter(['product' => 're-intel', 'sid' => $sid, 'org_id' => $orgId]), self::SECRET);
    }

    private function login()
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web'); // Sanctum::actingAs switched the default guard

        return $this->withHeaders(['Referer' => 'http://localhost:3742'])->postJson('/api/auth/login', ['email' => $this->user->email, 'password' => 'secret-pass']);
    }

    public function test_suspend_user_revokes_everything_and_blocks_sign_in(): void
    {
        $sid = $this->sid();
        $this->user->createToken('t');

        $this->asAdmin()->postJson("/api/admin/users/{$this->user->id}/suspend", ['reason' => 'Chargeback'])->assertOk()
            ->assertJsonPath('user.suspended_reason', 'Chargeback')
            ->assertJsonPath('user.suspended_by.email', $this->admin->email)
            ->assertJsonPath('sessions.0.revoked_reason', 'suspended');

        $this->assertSame(0, $this->user->tokens()->count());
        $this->sidStatus($sid)->assertJson(['active' => false, 'reason' => 'suspended']);
        $this->login()->assertForbidden()->assertJsonPath('code', 'account_suspended');
        $this->postJson('/api/product/user-status', ['product' => 're-intel', 'user_id' => $this->user->id], self::SECRET)
            ->assertJson(['exists' => true, 'active' => false, 'suspended' => true]);

        $e = AdminAuditLog::sole();
        $this->assertSame(['user.suspend', 'Chargeback', null], [$e->action, $e->reason, $e->before['suspended_at']]);
        $this->assertNotNull($e->after['suspended_at']);
    }

    public function test_verify_token_refuses_a_suspended_user(): void
    {
        $token = app(TokenService::class)->issueHandoffToken($this->user, 're-intel', null, $this->sid());
        $this->user->forceFill(['suspended_at' => now()])->save();

        $this->postJson('/api/verify-token', ['token' => $token], self::SECRET)->assertUnauthorized()->assertJsonPath('reason', 'suspended');
    }

    public function test_reactivate_user_lets_them_sign_in_again(): void
    {
        $this->asAdmin()->postJson("/api/admin/users/{$this->user->id}/suspend", ['reason' => 'x'])->assertOk();
        $this->postJson("/api/admin/users/{$this->user->id}/reactivate", ['reason' => 'Paid'])->assertOk()->assertJsonPath('user.suspended_at', null);

        $this->login()->assertOk();
        $this->assertSame(['user.suspend', 'user.reactivate'], AdminAuditLog::orderBy('id')->pluck('action')->all());
        $this->asAdmin()->postJson("/api/admin/users/{$this->user->id}/reactivate")->assertUnprocessable()->assertJsonPath('code', 'not_suspended');
    }

    public function test_suspend_guards(): void
    {
        $this->asAdmin()->postJson("/api/admin/users/{$this->user->id}/suspend")->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson("/api/admin/users/{$this->admin->id}/suspend", ['reason' => 'x'])->assertUnprocessable()->assertJsonPath('code', 'cannot_suspend_self');
        $other = User::factory()->create(['is_super_admin' => true]);
        $this->postJson("/api/admin/users/{$other->id}/suspend", ['reason' => 'x'])->assertUnprocessable()->assertJsonPath('code', 'cannot_suspend_super_admin');
        $this->postJson("/api/admin/users/{$this->user->id}/suspend", ['reason' => 'x'])->assertOk();
        $this->postJson("/api/admin/users/{$this->user->id}/suspend", ['reason' => 'x'])->assertUnprocessable()->assertJsonPath('code', 'already_suspended');
        $this->assertSame(1, AdminAuditLog::count(), 'refused actions are not audited');

        Sanctum::actingAs($this->user->fresh()->forceFill(['is_super_admin' => false]));
        $this->postJson("/api/admin/users/{$other->id}/suspend", ['reason' => 'x'])->assertForbidden();
    }

    public function test_suspend_org_blocks_its_context_only(): void
    {
        $sid = $this->sid();
        $this->asAdmin()->postJson("/api/admin/orgs/{$this->org->id}/suspend", ['reason' => 'Fraud'])->assertOk()
            ->assertJsonPath('organization.suspended_reason', 'Fraud')
            ->assertJsonPath('members.0.email', $this->user->email);

        $this->sidStatus($sid, $this->org->id)->assertJson(['active' => false, 'reason' => 'org_suspended']);
        $this->sidStatus($sid)->assertJson(['active' => true], 'personal context still works');
        $this->postJson('/api/product/user-status', ['product' => 're-intel', 'user_id' => $this->user->id, 'org_id' => $this->org->id], self::SECRET)
            ->assertJson(['active' => false, 'suspended' => false, 'org_suspended' => true, 'org_member' => true]);

        // Org-context verify-token and handoff are refused.
        $membership = OrgMember::with('organization')->where('org_id', $this->org->id)->first();
        $token = app(TokenService::class)->issueHandoffToken($this->user, 're-intel', $membership, $sid);
        $this->postJson('/api/verify-token', ['token' => $token], self::SECRET)->assertUnauthorized()->assertJsonPath('reason', 'org_suspended');

        $this->app['auth']->forgetGuards();
        $this->login()->assertOk();
        $handoff = $this->getJson('/api/auth/handoff?product=re-intel&redirect='.urlencode('http://app.test/intelligence/auth/callback'))->json('handoff_session');
        $this->postJson('/api/auth/handoff/complete', ['handoff_session' => $handoff, 'org_id' => $this->org->id])
            ->assertForbidden()->assertJsonPath('code', 'org_suspended');
        $this->postJson('/api/auth/handoff/complete', ['handoff_session' => $handoff])->assertOk();

        // Reactivated: the org context works again.
        $this->asAdmin()->postJson("/api/admin/orgs/{$this->org->id}/reactivate")->assertOk()->assertJsonPath('organization.suspended_at', null);
        $this->sidStatus(LoginSession::where('user_id', $this->user->id)->whereNull('revoked_at')->value('id'), $this->org->id)->assertJson(['active' => true]);
        $this->assertSame(['organization.suspend', 'organization.reactivate'], AdminAuditLog::orderBy('id')->pluck('action')->all());
    }

    public function test_sign_out_all_devices(): void
    {
        $sid = $this->sid();
        $this->user->createToken('t');

        $this->asAdmin()->postJson("/api/admin/users/{$this->user->id}/sign-out-all", ['reason' => 'Lost laptop'])->assertOk();
        $this->sidStatus($sid)->assertJson(['active' => false, 'reason' => 'admin_sign_out']);
        $this->assertSame(0, $this->user->tokens()->count());
        $this->assertSame(['active_sessions' => 1], AdminAuditLog::sole()->before);

        $this->postJson("/api/admin/users/{$this->admin->id}/sign-out-all")->assertUnprocessable()->assertJsonPath('code', 'cannot_target_self');
        $this->login()->assertOk();
    }

    public function test_verification_resend_and_mark_verified(): void
    {
        $this->user->forceFill(['email_verified_at' => null])->save();

        $this->asAdmin()->postJson("/api/admin/users/{$this->user->id}/verification/resend")->assertOk();
        Mail::assertSent(EmailVerificationMail::class);

        $this->postJson("/api/admin/users/{$this->user->id}/verification/mark-verified")->assertOk()
            ->assertJsonPath('user.email_verified_at', fn ($v) => $v !== null);
        $this->postJson("/api/admin/users/{$this->user->id}/verification/resend")->assertUnprocessable()->assertJsonPath('code', 'already_verified');
        $this->postJson("/api/admin/users/{$this->user->id}/verification/mark-verified")->assertUnprocessable();

        $this->assertSame(['user.verification_resend', 'user.mark_verified'], AdminAuditLog::orderBy('id')->pluck('action')->all());
    }

    public function test_detail_payloads(): void
    {
        $this->sid();
        $this->asAdmin()->getJson("/api/admin/users/{$this->user->id}")->assertOk()
            ->assertJsonStructure([
                'user' => ['id', 'name', 'email', 'avatar_url', 'timezone', 'label', 'is_super_admin', 'email_verified_at', 'created_at', 'suspended_at', 'suspended_reason', 'suspended_by'],
                'organizations' => [['id', 'name', 'slug', 'role', 'suspended']],
                'sessions' => [['id', 'user_agent', 'ip', 'created_at', 'last_seen_at', 'revoked_at', 'revoked_reason']],
                'credits' => ['wallets'],
                'audit',
            ])
            ->assertJsonPath('organizations.0.name', 'Acme');

        $this->getJson("/api/admin/orgs/{$this->org->id}")->assertOk()
            ->assertJsonStructure([
                'organization' => ['id', 'name', 'slug', 'label', 'suspended_at', 'suspended_reason', 'suspended_by', 'member_count'],
                'members' => [['id', 'name', 'email', 'role', 'products']],
                'seats', 'credits' => ['wallets'], 'audit',
            ])
            ->assertJsonPath('organization.member_count', 1);
        $this->assertSame(0, AdminAuditLog::count(), 'reads are not audited');
    }
}
