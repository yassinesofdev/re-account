<?php

namespace Tests\Feature\Auth;

use App\Mail\EmailChangedMail;
use App\Mail\EmailVerificationMail;
use App\Mail\PasswordResetMail;
use App\Models\Organization;
use App\Models\OrgInvite;
use App\Models\OrgMember;
use App\Models\Product;
use App\Models\User;
use App\Services\Settings;
use App\Services\TokenService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * RE-Account auth audit fixes (2026-12-03): reset expiry + reuse, rate limits, email change,
 * verified email for product handoff / invites, lowercase emails, login redirect origins.
 */
class AuthAuditFixesTest extends TestCase
{
    use RefreshDatabase;

    private const SPA = ['Referer' => 'http://localhost:3742'];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function resetToken(User $user): string
    {
        $plain = null;
        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertOk();
        Mail::assertSent(PasswordResetMail::class, function (PasswordResetMail $m) use (&$plain) {
            preg_match('/token=([^&]+)/', $m->resetUrl ?? '', $x);
            $plain = isset($x[1]) ? urldecode($x[1]) : null;

            return true;
        });

        return (string) $plain;
    }

    private function reset(User $user, string $token)
    {
        return $this->postJson('/api/auth/reset-password', ['email' => $user->email, 'token' => $token, 'password' => 'brand-new-pass', 'password_confirmation' => 'brand-new-pass']);
    }

    // --- 1. Password reset expiry + reuse ----------------------------------------------------

    public function test_reset_link_works_once_and_expires(): void
    {
        $user = User::factory()->create();
        DB::table('password_reset_tokens')->insert(['email' => $user->email, 'token' => Hash::make('tok-1'), 'created_at' => now()->subMinutes(59)]);
        $this->reset($user, 'tok-1')->assertOk();
        $this->reset($user, 'tok-1')->assertUnprocessable()->assertJsonValidationErrors('token');

        DB::table('password_reset_tokens')->insert(['email' => $user->email, 'token' => Hash::make('tok-2'), 'created_at' => now()->subMinutes(61)]);
        $this->reset($user, 'tok-2')->assertUnprocessable();
        $this->assertSame(0, DB::table('password_reset_tokens')->count(), 'the expired row is removed');

        config(['security.password_reset_minutes' => 180]);
        DB::table('password_reset_tokens')->insert(['email' => $user->email, 'token' => Hash::make('tok-3'), 'created_at' => now()->subMinutes(170)]);
        $this->reset($user, 'tok-3')->assertOk();
    }

    // --- 2. Rate limits -------------------------------------------------------------------

    public function test_login_is_rate_limited_per_email_and_ip_with_a_friendly_429(): void
    {
        $user = User::factory()->create(['password' => 'right-pass']);
        foreach (range(1, 5) as $_) {
            $this->withHeaders(self::SPA)->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'wrong'])->assertUnprocessable();
        }
        $this->withHeaders(self::SPA)->postJson('/api/auth/login', ['email' => strtoupper($user->email), 'password' => 'wrong'])
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('code', 'too_many_attempts')
            ->assertJson(fn ($j) => $j->where('message', fn ($m) => str_starts_with($m, 'Too many attempts. Try again in'))->etc());

        // Another email from the same IP is still allowed (until the per-IP limit).
        $other = User::factory()->create(['password' => 'right-pass']);
        $this->withHeaders(self::SPA)->postJson('/api/auth/login', ['email' => $other->email, 'password' => 'right-pass'])->assertOk();
    }

    public function test_forgot_register_and_product_routes_are_limited(): void
    {
        config(['security.rate_limits.forgot_password' => [2, 15], 'security.rate_limits.register' => [1, 60], 'security.rate_limits.product' => [2, 1]]);
        foreach (range(1, 2) as $_) {
            $this->postJson('/api/auth/forgot-password', ['email' => 'x@example.com'])->assertOk();
        }
        $this->postJson('/api/auth/forgot-password', ['email' => 'x@example.com'])->assertStatus(429);

        $body = fn ($e) => ['name' => 'N', 'email' => $e, 'password' => 'password1', 'password_confirmation' => 'password1'];
        $this->withHeaders(self::SPA)->postJson('/api/auth/register', $body('a@example.com'))->assertOk();
        $this->withHeaders(self::SPA)->postJson('/api/auth/register', $body('b@example.com'))->assertStatus(429);

        Product::factory()->create(['slug' => 're-intel', 'is_active' => true, 'secret_key' => Hash::make('s')]);
        $h = ['X-Product-Secret' => 's'];
        $this->getJson('/api/product/settings?product=re-intel', $h)->assertOk();
        $this->getJson('/api/product/settings?product=re-intel', $h)->assertOk();
        $this->getJson('/api/product/settings?product=re-intel', $h)->assertStatus(429);
    }

    // --- 3. Email change --------------------------------------------------------------------

    public function test_email_change_needs_the_password_clears_verification_and_notifies_both(): void
    {
        $user = User::factory()->create(['email' => 'old@example.com', 'password' => 'my-password']);
        Sanctum::actingAs($user);

        $this->putJson('/api/profile', ['email' => 'new@example.com'])->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->putJson('/api/profile', ['email' => 'new@example.com', 'current_password' => 'wrong'])->assertUnprocessable();
        $this->assertSame('old@example.com', $user->fresh()->email);

        $this->putJson('/api/profile', ['email' => ' New@Example.com ', 'current_password' => 'my-password'])->assertOk()
            ->assertJsonPath('user.email', 'new@example.com')
            ->assertJsonPath('user.email_verified_at', null);
        Mail::assertSent(EmailVerificationMail::class, fn ($m) => $m->hasTo('new@example.com'));
        Mail::assertSent(EmailChangedMail::class, fn ($m) => $m->hasTo('old@example.com'));

        // Same email (any case) and name-only updates need no password.
        $this->putJson('/api/profile', ['email' => 'NEW@example.com', 'name' => 'Renamed'])->assertOk();
    }

    public function test_a_verification_link_for_the_old_address_cannot_verify_the_new_one(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'old@example.com']);
        $oldLink = app(TokenService::class)->issueEmailVerificationToken($user);
        $user->forceFill(['email' => 'new@example.com'])->save();

        $this->postJson("/api/auth/verify-email/{$oldLink}")->assertUnprocessable();
        $this->assertNull($user->fresh()->email_verified_at);

        $newLink = app(TokenService::class)->issueEmailVerificationToken($user->fresh());
        $this->postJson("/api/auth/verify-email/{$newLink}")->assertOk();
        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    // --- 4. Verified email for product handoff and invites --------------------------------------

    public function test_unverified_users_cannot_open_a_product_until_verified(): void
    {
        Product::factory()->create(['slug' => 're-intel', 'is_active' => true, 'secret_key' => Hash::make('s'),
            'redirect_url' => 'http://app.test/intelligence/auth/callback']);
        $user = User::factory()->unverified()->create(['password' => 'pass-word']);
        $handoff = $this->getJson('/api/auth/handoff?product=re-intel&redirect='.urlencode('http://app.test/intelligence/auth/callback'))->json('handoff_session');

        $this->withHeaders(self::SPA)->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'pass-word'])->assertOk();
        $this->getJson('/api/auth/handoff/places?handoff_session='.urlencode($handoff))->assertForbidden()->assertJsonPath('code', 'email_unverified');
        $this->postJson('/api/auth/handoff/complete', ['handoff_session' => $handoff])->assertForbidden()
            ->assertJsonPath('code', 'email_unverified')->assertJsonPath('email', $user->email);

        $user->forceFill(['email_verified_at' => now()])->save();
        $this->app['auth']->forgetGuards(); // reload the signed-in user
        $this->postJson('/api/auth/handoff/complete', ['handoff_session' => $handoff])->assertOk();
    }

    public function test_super_admins_are_exempt_and_the_setting_turns_it_off(): void
    {
        Product::factory()->create(['slug' => 're-intel', 'is_active' => true, 'secret_key' => Hash::make('s'),
            'redirect_url' => 'http://app.test/intelligence/auth/callback']);
        $handoff = fn () => $this->getJson('/api/auth/handoff?product=re-intel&redirect='.urlencode('http://app.test/intelligence/auth/callback'))->json('handoff_session');

        $admin = User::factory()->unverified()->create(['is_super_admin' => true, 'password' => 'pass-word']);
        $this->withHeaders(self::SPA)->postJson('/api/auth/login', ['email' => $admin->email, 'password' => 'pass-word', 'handoff_session' => $handoff()])->assertOk();

        app(Settings::class)->update(['require_verified_email' => false]);
        $this->app['auth']->forgetGuards();
        $user = User::factory()->unverified()->create(['password' => 'pass-word']);
        $this->withHeaders(self::SPA)->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'pass-word', 'handoff_session' => $handoff()])->assertOk();
    }

    public function test_unverified_users_cannot_accept_invites(): void
    {
        $owner = User::factory()->create();
        $org = Organization::factory()->create(['created_by' => $owner->id]);
        OrgMember::create(['org_id' => $org->id, 'user_id' => $owner->id, 'role' => 'owner', 'joined_at' => now()]);
        $user = User::factory()->unverified()->create(['email' => 'guest@example.com']);
        $token = Str::random(40);
        OrgInvite::create(['org_id' => $org->id, 'email' => 'Guest@Example.com', 'role' => 'member', 'token' => hash('sha256', $token), 'invited_by' => $owner->id, 'expires_at' => now()->addDay()]);

        Sanctum::actingAs($user);
        $this->postJson("/api/invites/{$token}/accept")->assertForbidden()->assertJsonPath('code', 'email_unverified');

        $user->forceFill(['email_verified_at' => now()])->save();
        $this->postJson("/api/invites/{$token}/accept")->assertOk();
    }

    // --- 5. Lowercase emails ------------------------------------------------------------------

    public function test_emails_are_stored_and_matched_lowercase(): void
    {
        $this->withHeaders(self::SPA)->postJson('/api/auth/register', ['name' => 'Mixed', 'email' => '  Mixed.Case@Example.COM ', 'password' => 'password1', 'password_confirmation' => 'password1'])->assertOk();
        $this->assertDatabaseHas('users', ['email' => 'mixed.case@example.com']);

        $this->withHeaders(self::SPA)->postJson('/api/auth/register', ['name' => 'Dup', 'email' => 'MIXED.case@example.com', 'password' => 'password1', 'password_confirmation' => 'password1'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->withHeaders(self::SPA)->postJson('/api/auth/login', ['email' => 'MIXED.CASE@example.com', 'password' => 'password1'])->assertOk();

        $this->postJson('/api/auth/forgot-password', ['email' => 'Mixed.Case@Example.com'])->assertOk();
        Mail::assertSent(PasswordResetMail::class);
    }

    public function test_the_database_refuses_case_duplicates(): void
    {
        User::factory()->create(['email' => 'one@example.com']);
        $this->expectException(QueryException::class);
        DB::table('users')->insert(['id' => (string) Str::uuid(), 'name' => 'x', 'email' => 'ONE@example.com', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
    }

    // --- 9. Login redirect origins -----------------------------------------------------------

    public function test_redirect_origins_come_from_the_products(): void
    {
        Product::factory()->create(['slug' => 're-intel', 'is_active' => true, 'redirect_url' => 'http://app.test:3741/intelligence/auth/callback',
            'tenant_redirect_url' => 'http://{tenant}.app.test:3741/intelligence/auth/callback']);
        Product::factory()->create(['slug' => 'off', 'is_active' => false, 'redirect_url' => 'https://inactive.test/cb']);

        $this->getJson('/api/auth/redirect-origins')->assertOk()->assertExactJson([
            'origins' => ['http://app.test:3741'],
            'tenant_templates' => ['http://{tenant}.app.test:3741'],
        ]);
    }
}
