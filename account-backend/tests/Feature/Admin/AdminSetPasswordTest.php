<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** PUT /api/admin/users/{user}/password — super admin sets another user's password. */
class AdminSetPasswordTest extends TestCase
{
    use RefreshDatabase;

    private const NEW = 'N3w-Strong-Pass!';

    private User $admin;

    private User $target;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['is_super_admin' => true]);
        $this->target = User::factory()->create(['password' => 'old-password', 'remember_token' => 'old-remember']);
    }

    private function setPw(User $user, array $body)
    {
        return $this->putJson("/api/admin/users/{$user->id}/password", $body);
    }

    public function test_super_admin_sets_password_signs_user_out_everywhere_and_logs_it(): void
    {
        config(['session.driver' => 'database']);
        Log::spy();

        $this->target->createToken('a');
        $this->target->createToken('b');
        $other = User::factory()->create();
        $other->createToken('keep');
        foreach ([[$this->target, 's1'], [$this->target, 's2'], [$other, 's3']] as [$u, $id]) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $u->id, 'payload' => '', 'last_activity' => time()]);
        }

        Sanctum::actingAs($this->admin);
        $this->setPw($this->target, ['password' => self::NEW, 'password_confirmation' => self::NEW])
            ->assertOk()
            ->assertJson(['message' => "Password updated; {$this->target->email} was signed out everywhere."]);

        $this->target->refresh();
        $this->assertSame(0, $this->target->tokens()->count());
        $this->assertSame(1, $other->tokens()->count());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $this->target->id)->count());
        $this->assertSame(1, DB::table('sessions')->where('user_id', $other->id)->count());
        $this->assertNotSame('old-remember', $this->target->remember_token);

        Log::shouldHaveReceived('info')->withArgs(function ($msg, $ctx) {
            return $msg === 'admin.user_password_set'
                && $ctx['admin_id'] === $this->admin->id && $ctx['admin_email'] === $this->admin->email
                && $ctx['target_user_id'] === $this->target->id && $ctx['target_user_email'] === $this->target->email
                && isset($ctx['at'])
                && ! str_contains(json_encode($ctx), self::NEW);
        })->once();

    }

    public function test_old_password_stops_working_and_new_one_signs_in(): void
    {
        Sanctum::actingAs($this->admin);
        $this->setPw($this->target, ['password' => self::NEW, 'password_confirmation' => self::NEW])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->withHeaders(['Referer' => 'http://localhost:3742'])
            ->postJson('/api/auth/login', ['email' => $this->target->email, 'password' => 'old-password'])
            ->assertStatus(422)->assertJsonValidationErrors('email');
        $this->withHeaders(['Referer' => 'http://localhost:3742'])
            ->postJson('/api/auth/login', ['email' => $this->target->email, 'password' => self::NEW])
            ->assertOk();
    }

    public function test_non_super_admin_is_forbidden(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->setPw($this->target, ['password' => self::NEW, 'password_confirmation' => self::NEW])->assertForbidden();
    }

    public function test_guest_is_unauthenticated(): void
    {
        $this->setPw($this->target, ['password' => self::NEW, 'password_confirmation' => self::NEW])->assertUnauthorized();
    }

    public function test_cannot_change_own_password_here(): void
    {
        Sanctum::actingAs($this->admin);
        $this->setPw($this->admin, ['password' => self::NEW, 'password_confirmation' => self::NEW])
            ->assertStatus(422)
            ->assertJson(['message' => 'Change your own password from your Profile.']);
    }

    public function test_weak_or_mismatched_password_is_rejected(): void
    {
        Sanctum::actingAs($this->admin);
        $this->setPw($this->target, ['password' => 'short', 'password_confirmation' => 'short'])
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $this->setPw($this->target, ['password' => self::NEW, 'password_confirmation' => 'something-else'])
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $this->setPw($this->target, [])->assertStatus(422)->assertJsonValidationErrors('password');
    }
}
