<?php

namespace Tests\Feature\Auth;

use App\Models\Product;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Session length settings (2026-12-03): RE-Account's web session + the products' (product/settings). */
class SessionLengthTest extends TestCase
{
    use RefreshDatabase;

    private function sessionCookieExpiry($response): ?int
    {
        foreach ($response->headers->getCookies() as $c) {
            if ($c->getName() === config('session.cookie')) {
                return $c->getExpiresTime();
            }
        }

        return null;
    }

    public function test_the_account_session_lasts_the_configured_days_and_slides(): void
    {
        $user = User::factory()->create(['password' => 'pass-word']);
        $res = $this->withHeaders(['Referer' => 'http://localhost:3742'])->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'pass-word'])->assertOk();

        $this->assertSame(7 * 24 * 60, config('session.lifetime'));
        $this->assertEqualsWithDelta(now()->addDays(7)->timestamp, $this->sessionCookieExpiry($res), 5);

        // Sliding: a later request re-issues the cookie for the full length again.
        $this->travel(3)->hours();
        $me = $this->withHeaders(['Referer' => 'http://localhost:3742'])->getJson('/api/auth/me')->assertOk();
        $this->assertEqualsWithDelta(now()->addDays(7)->timestamp, $this->sessionCookieExpiry($me), 5);

        app(Settings::class)->update(['account_session_days' => 2]);
        $this->withHeaders(['Referer' => 'http://localhost:3742'])->getJson('/api/auth/me')->assertOk();
        $this->assertSame(2 * 24 * 60, config('session.lifetime'));
    }

    public function test_products_read_the_product_session_length(): void
    {
        Product::factory()->create(['slug' => 're-intel', 'is_active' => true, 'secret_key' => Hash::make('s')]);
        app(Settings::class)->update(['product_session_days' => 14]);

        $this->getJson('/api/product/settings?product=re-intel', ['X-Product-Secret' => 's'])->assertOk()->assertJsonPath('session_days', 14);
    }

    public function test_lengths_are_validated(): void
    {
        $this->actingAs(User::factory()->create(['is_super_admin' => true]));
        $this->putJson('/api/admin/security', ['account_session_days' => 0])->assertUnprocessable();
        $this->putJson('/api/admin/security', ['product_session_days' => 91])->assertUnprocessable();
        $this->putJson('/api/admin/security', ['account_session_days' => 30, 'product_session_days' => 30])->assertOk()
            ->assertJsonPath('settings.account_session_days', 30);
    }
}
