<?php

namespace Tests\Feature\Admin;

use App\Http\Middleware\AuditAdminWrites;
use App\Models\AdminAuditLog;
use App\Models\Organization;
use App\Models\Product;
use App\Models\User;
use App\Services\AdminAudit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\TestCase;

/** Admin audit log (.project/plans/admin-accounts.md): service, middleware, endpoint. */
class AdminAuditTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['is_super_admin' => true]);
        Sanctum::actingAs($this->admin);
    }

    public function test_every_admin_write_route_is_mapped_or_self_audited(): void
    {
        $selfAudited = ['suspend', 'reactivate', 'sign-out-all', 'verification/resend', 'verification/mark-verified'];
        $unmapped = [];
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/admin/')) {
                continue;
            }
            foreach (array_diff($route->methods(), ['GET', 'HEAD']) as $method) {
                $key = "{$method} {$route->uri()}";
                $self = collect($selfAudited)->contains(fn ($s) => str_ends_with($route->uri(), $s));
                // The billing specialist's subscription routes record their own entries.
                $billing = str_contains($route->uri(), '/subscription');
                if (! isset(AuditAdminWrites::ACTIONS[$key]) && ! $self && ! $billing) {
                    $unmapped[] = $key;
                }
            }
        }
        $this->assertSame([], $unmapped, 'Admin writes without an audit action name');
    }

    public function test_service_drops_secrets_and_is_append_only(): void
    {
        $target = User::factory()->create();
        $entry = app(AdminAudit::class)->record('user.test', $target, ['password' => 'x', 'name' => 'A'], ['nested' => ['api_key' => 'k', 'remember_token' => 't', 'ok' => 1]], '  why  ');

        $this->assertSame(['name' => 'A'], $entry->before);
        $this->assertSame(['nested' => ['ok' => 1]], $entry->after);
        $this->assertSame('why', $entry->reason);
        $this->assertSame(['user', $target->id], [$entry->target_type, $entry->target_id]);
        $this->assertSame($this->admin->id, $entry->actor_id);

        $this->expectException(LogicException::class);
        $entry->update(['action' => 'changed']);
    }

    public function test_delete_is_refused(): void
    {
        $entry = app(AdminAudit::class)->record('x.y');
        $this->expectException(LogicException::class);
        $entry->delete();
    }

    public function test_label_write_is_recorded_with_before_and_after(): void
    {
        $org = Organization::factory()->create(['created_by' => $this->admin->id]);
        $this->putJson("/api/admin/orgs/{$org->id}/label", ['label' => 'partner'])->assertOk();

        $e = AdminAuditLog::sole();
        $this->assertSame(['organization.label', 'organization', $org->id], [$e->action, $e->target_type, $e->target_id]);
        $this->assertSame(['label' => null], $e->before);
        $this->assertSame('partner', $e->after['label']);
        $this->assertSame(['label' => 'partner'], $e->after['request']);
    }

    public function test_password_set_records_no_password(): void
    {
        $target = User::factory()->create();
        $this->putJson("/api/admin/users/{$target->id}/password", ['password' => 'N3w-Strong-Pass!', 'password_confirmation' => 'N3w-Strong-Pass!'])->assertOk();

        $e = AdminAuditLog::sole();
        $this->assertSame('user.password_set', $e->action);
        $this->assertStringNotContainsString('N3w-Strong-Pass!', json_encode([$e->before, $e->after]));
        $this->assertStringNotContainsString('password', json_encode([$e->before, $e->after]));
    }

    public function test_settings_writes_record_the_keys_sent(): void
    {
        $this->putJson('/api/admin/security', ['max_sessions_per_user' => 3])->assertOk();

        $e = AdminAuditLog::sole();
        $this->assertSame(['settings.security', 'settings', 'security'], [$e->action, $e->target_type, $e->target_id]);
        $this->assertSame(['max_sessions_per_user' => 1], $e->before);
        $this->assertSame(['max_sessions_per_user' => 3], $e->after);
    }

    public function test_failed_writes_are_not_recorded_and_product_crud_is(): void
    {
        $this->putJson('/api/admin/security', ['max_sessions_per_user' => 0])->assertUnprocessable();
        $this->assertSame(0, AdminAuditLog::count());

        $product = Product::factory()->create(['name' => 'Old']);
        $this->putJson("/api/admin/products/{$product->id}", ['name' => 'New'])->assertOk();
        $e = AdminAuditLog::sole();
        $this->assertSame('product.update', $e->action);
        $this->assertSame('Old', $e->before['name']);
        $this->assertSame('New', $e->after['name']);
    }

    public function test_credits_adjust_targets_the_owner(): void
    {
        $user = User::factory()->create();
        $this->postJson('/api/admin/credits/adjust', ['owner_type' => 'user', 'owner_id' => $user->id, 'amount' => 50, 'reason' => 'goodwill'])->assertOk();

        $e = AdminAuditLog::sole();
        $this->assertSame(['credits.adjust', 'user', $user->id, 'goodwill'], [$e->action, $e->target_type, $e->target_id, $e->reason]);
    }

    public function test_audit_endpoint_filters_and_labels(): void
    {
        $u = User::factory()->create(['email' => 'target@x.test']);
        $audit = app(AdminAudit::class);
        $audit->record('user.suspend', $u, null, null, 'r');
        $audit->record('user.reactivate', $u);
        $audit->record('settings.tax', ['type' => 'settings', 'id' => 'tax']);

        $this->getJson('/api/admin/audit')->assertOk()->assertJsonPath('total', 3)
            ->assertJsonPath('data.0.action', 'settings.tax');
        $this->getJson("/api/admin/audit?target_type=user&target_id={$u->id}")->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.target_label', 'target@x.test')
            ->assertJsonPath('data.1.actor.email', $this->admin->email)
            ->assertJsonPath('data.1.reason', 'r');
        $this->getJson('/api/admin/audit?action=user.')->assertJsonPath('total', 2);
        $this->getJson('/api/admin/audit?action=user.suspend')->assertJsonPath('total', 1);
        $this->getJson("/api/admin/audit?actor_id={$this->admin->id}")->assertJsonPath('total', 3);
        $this->getJson('/api/admin/audit?from=2000-01-01&to='.now()->toDateString())->assertJsonPath('total', 3);
        $this->getJson('/api/admin/audit?to=2000-01-01')->assertJsonPath('total', 0);
        $this->getJson('/api/admin/audit/actions')->assertExactJson(['actions' => ['settings.tax', 'user.reactivate', 'user.suspend']]);
    }

    public function test_non_super_admins_cannot_read_the_log(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/admin/audit')->assertForbidden();
    }
}
