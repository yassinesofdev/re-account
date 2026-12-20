<?php

namespace Tests\Feature\Auth;

use App\Models\LoginSession;
use App\Models\Product;
use App\Models\User;
use App\Services\AuthService;
use App\Services\LoginSessionService;
use App\Services\Settings;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * One account, one sign-in (.project/plans/single-session.md): login sessions (`sid`), the
 * login.session middleware, the sid in handoff tokens / verify-token, and product/session-status.
 */
class LoginSessionTest extends TestCase
{
    use RefreshDatabase;

    private const SPA = ['Referer' => 'http://localhost:3742'];

    private const SECRET = ['X-Product-Secret' => 'intel-secret'];

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Product::factory()->create([
            'slug' => 're-intel', 'is_active' => true, 'secret_key' => Hash::make('intel-secret'),
            'redirect_url' => 'http://app.test/intelligence/auth/callback',
        ]);
        $this->user = User::factory()->create(['password' => 'secret-pass']);
    }

    /** Sign in like a fresh browser; returns its sid. */
    private function signIn(?User $user = null): string
    {
        $this->forgetBrowser();
        $this->withHeaders(self::SPA)->postJson('/api/auth/login', ['email' => ($user ?? $this->user)->email, 'password' => 'secret-pass'])->assertOk();

        return session(LoginSessionService::SESSION_KEY);
    }

    /** A request from the browser holding `$sid` (its RE-Account cookie session). */
    private function asBrowser(string $sid, ?User $user = null)
    {
        $this->forgetBrowser();

        return $this->withHeaders(self::SPA)->withSession([
            Auth::guard('web')->getName() => ($user ?? $this->user)->id,
            LoginSessionService::SESSION_KEY => $sid,
        ]);
    }

    private function forgetBrowser(): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }

    private function sidStatus(string $sid)
    {
        return $this->postJson('/api/product/session-status', ['product' => 're-intel', 'sid' => $sid], self::SECRET);
    }

    public function test_a_second_sign_in_replaces_the_first(): void
    {
        $a = $this->signIn();
        $b = $this->signIn();

        $this->assertNotSame($a, $b);
        $this->asBrowser($a)->getJson('/api/auth/me')->assertUnauthorized()
            ->assertJson(['code' => 'session_replaced', 'message' => 'You were signed out because your account was used on another device.']);
        $this->asBrowser($b)->getJson('/api/auth/me')->assertOk()->assertJsonPath('user.id', $this->user->id);

        $this->sidStatus($a)->assertExactJson(['active' => false, 'reason' => 'replaced', 'user_id' => $this->user->id]);
        $this->sidStatus($b)->assertExactJson(['active' => true, 'reason' => null, 'user_id' => $this->user->id]);
    }

    public function test_other_users_are_not_affected(): void
    {
        $other = User::factory()->create(['password' => 'secret-pass']);
        $mine = $this->signIn();
        $this->signIn($other);

        $this->sidStatus($mine)->assertJsonPath('active', true);
    }

    public function test_max_sessions_setting_keeps_the_newest_n(): void
    {
        app(Settings::class)->update(['max_sessions_per_user' => 2]);
        $a = $this->signIn();
        $b = $this->signIn();
        $c = $this->signIn();

        $this->sidStatus($a)->assertJsonPath('reason', 'replaced');
        $this->sidStatus($b)->assertJsonPath('active', true);
        $this->sidStatus($c)->assertJsonPath('active', true);
    }

    public function test_super_admins_are_included(): void
    {
        $this->user->forceFill(['is_super_admin' => true])->save();
        $a = $this->signIn();
        $this->signIn();

        $this->asBrowser($a)->getJson('/api/admin/users')->assertUnauthorized()->assertJsonPath('code', 'session_replaced');
    }

    public function test_a_session_without_sid_is_ended(): void
    {
        $this->forgetBrowser();
        $this->withHeaders(self::SPA)->withSession([Auth::guard('web')->getName() => $this->user->id])
            ->getJson('/api/auth/me')->assertUnauthorized()
            ->assertJson(['code' => 'session_ended', 'reason' => 'unknown']);
    }

    public function test_a_sid_of_another_user_is_refused(): void
    {
        $other = User::factory()->create(['password' => 'secret-pass']);
        $otherSid = $this->signIn($other);

        $this->asBrowser($otherSid, $this->user)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_handoff_from_the_same_browser_reuses_its_sid(): void
    {
        $sid = $this->signIn();
        $handoff = $this->getJson('/api/auth/handoff?product=re-intel&redirect='.urlencode('http://app.test/intelligence/auth/callback'))->json('handoff_session');

        $url = $this->asBrowser($sid)->postJson('/api/auth/handoff/complete', ['handoff_session' => $handoff])->assertOk()->json('redirect_url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

        $this->assertSame($sid, app(TokenService::class)->decode($q['token'])['sid']);
        $this->postJson('/api/verify-token', ['token' => $q['token']], self::SECRET)->assertOk()
            ->assertJsonPath('login_session_id', $sid);
        $this->assertSame(1, LoginSession::count());
    }

    public function test_login_with_handoff_puts_the_new_sid_in_the_token(): void
    {
        $handoff = $this->getJson('/api/auth/handoff?product=re-intel&redirect='.urlencode('http://app.test/intelligence/auth/callback'))->json('handoff_session');
        $url = $this->withHeaders(self::SPA)->postJson('/api/auth/login', ['email' => $this->user->email, 'password' => 'secret-pass', 'handoff_session' => $handoff])->json('redirect_url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

        $this->assertSame(session(LoginSessionService::SESSION_KEY), app(TokenService::class)->decode($q['token'])['sid']);
    }

    public function test_verify_token_refuses_a_revoked_or_missing_sid(): void
    {
        $tokens = app(TokenService::class);
        $a = $this->signIn();
        $minted = $tokens->issueHandoffToken($this->user, 're-intel', null, $a);
        $this->signIn(); // another device, before A's product callback ran

        $this->postJson('/api/verify-token', ['token' => $minted], self::SECRET)->assertUnauthorized()->assertJsonPath('code', 'session_replaced');
        $this->postJson('/api/verify-token', ['token' => $tokens->issueHandoffToken($this->user, 're-intel')], self::SECRET)
            ->assertUnauthorized()->assertJsonPath('code', 'session_ended');
    }

    public function test_logout_ends_the_sid_for_products(): void
    {
        $sid = $this->signIn();
        $this->asBrowser($sid)->postJson('/api/auth/logout')->assertOk();

        $this->sidStatus($sid)->assertJson(['active' => false, 'reason' => 'logout']);
    }

    public function test_password_reset_ends_every_sid(): void
    {
        $sid = $this->signIn();
        DB::table('password_reset_tokens')->insert(['email' => $this->user->email, 'token' => Hash::make('tok'), 'created_at' => now()]);

        $this->assertTrue(app(AuthService::class)->resetPassword($this->user->email, 'tok', 'new-password-1'));
        $this->sidStatus($sid)->assertJson(['active' => false, 'reason' => 'password_reset']);
    }

    public function test_admin_password_set_ends_every_sid(): void
    {
        $sid = $this->signIn();
        $this->forgetBrowser();
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));
        $this->putJson("/api/admin/users/{$this->user->id}/password", ['password' => 'N3w-Strong-Pass!', 'password_confirmation' => 'N3w-Strong-Pass!'])->assertOk();

        $this->sidStatus($sid)->assertJson(['active' => false, 'reason' => 'admin']);
    }

    public function test_own_password_change_keeps_this_sign_in_and_ends_the_others(): void
    {
        app(Settings::class)->update(['max_sessions_per_user' => 2]);
        $other = $this->signIn();
        $mine = $this->signIn();

        $this->asBrowser($mine)->putJson('/api/profile', ['current_password' => 'secret-pass', 'password' => 'new-password-1', 'password_confirmation' => 'new-password-1'])->assertOk();

        $this->sidStatus($mine)->assertJsonPath('active', true);
        $this->sidStatus($other)->assertJson(['active' => false, 'reason' => 'password_changed']);
    }

    public function test_session_status_needs_the_product_secret_and_handles_unknown_sids(): void
    {
        $sid = $this->signIn();
        $this->postJson('/api/product/session-status', ['product' => 're-intel', 'sid' => $sid], ['X-Product-Secret' => 'wrong'])->assertUnauthorized();
        $this->postJson('/api/product/session-status', ['product' => 're-intel', 'sid' => $sid])->assertUnauthorized();

        $this->sidStatus('not-a-uuid')->assertExactJson(['active' => false, 'reason' => 'unknown', 'user_id' => null]);
        $this->sidStatus('00000000-0000-4000-8000-000000000000')->assertJsonPath('reason', 'unknown');
    }

    public function test_deleting_the_user_ends_their_sids(): void
    {
        $sid = $this->signIn();
        $this->user->delete();

        $this->sidStatus($sid)->assertJsonPath('reason', 'unknown');
    }

    public function test_product_settings_expose_the_session_check_settings(): void
    {
        app(Settings::class)->update(['session_check_seconds' => 30, 'session_fail_open_minutes' => 5]);

        $this->getJson('/api/product/settings?product=re-intel', self::SECRET)->assertOk()
            ->assertJson(['session_check_seconds' => 30, 'session_fail_open_minutes' => 5]);
    }

    public function test_simultaneous_sign_ins_leave_exactly_one_active(): void
    {
        $service = app(LoginSessionService::class);
        $request = request();
        foreach (range(1, 5) as $_) {
            $service->start($this->user, $request);
        }

        $this->assertSame(1, LoginSession::where('user_id', $this->user->id)->whereNull('revoked_at')->count());
    }
}
