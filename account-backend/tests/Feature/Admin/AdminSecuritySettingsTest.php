<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** GET|PUT /api/admin/security: sign-in session settings (Admin → Security). */
class AdminSecuritySettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_reads_and_updates_the_session_settings(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));

        $defaults = ['max_sessions_per_user' => 1, 'session_check_seconds' => 60, 'session_fail_open_minutes' => 15, 'require_verified_email' => true, 'account_session_days' => 7, 'product_session_days' => 7];
        $this->getJson('/api/admin/security')->assertOk()->assertExactJson(['settings' => $defaults, 'defaults' => $defaults]);

        $this->putJson('/api/admin/security', ['max_sessions_per_user' => 2, 'session_check_seconds' => 30, 'credits_enforced' => true])
            ->assertOk()
            ->assertJsonPath('settings', ['max_sessions_per_user' => 2, 'session_check_seconds' => 30, 'session_fail_open_minutes' => 15, 'account_session_days' => 7, 'product_session_days' => 7, 'require_verified_email' => true]);

        // Only the security keys are accepted here.
        $this->getJson('/api/admin/credits/settings')->assertJsonPath('settings.credits_enforced', false);
    }

    public function test_invalid_values_are_rejected(): void
    {
        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));

        $this->putJson('/api/admin/security', ['max_sessions_per_user' => 0])->assertUnprocessable()->assertJsonValidationErrors('max_sessions_per_user');
        $this->putJson('/api/admin/security', ['session_check_seconds' => 1])->assertUnprocessable()->assertJsonValidationErrors('session_check_seconds');
        $this->putJson('/api/admin/security', ['session_fail_open_minutes' => -1])->assertUnprocessable();
    }

    public function test_non_super_admins_are_refused(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/admin/security')->assertForbidden();
        $this->putJson('/api/admin/security', ['max_sessions_per_user' => 5])->assertForbidden();
    }
}
