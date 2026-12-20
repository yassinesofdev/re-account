<?php

namespace Tests\Feature\Credits;

use App\Models\CreditLedgerEntry;
use App\Models\CreditLot;
use App\Models\CreditWallet;
use App\Models\Organization;
use App\Models\User;
use App\Services\Credits\CreditService;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Purchased-credit expiry job and super-admin manual adjustments. */
class CreditExpiryAdjustTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-15 10:00:00');
        app(Settings::class)->update(['credit_period' => 'calendar']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function wallet(User $u): CreditWallet
    {
        return CreditWallet::where('kind', 'personal')->where('user_id', $u->id)->sole();
    }

    public function test_expiry_job_expires_what_is_left_of_old_lots(): void
    {
        app(Settings::class)->update(['purchased_credits_expiry_months' => 1]);
        $u = User::factory()->create();
        $credits = app(CreditService::class);
        $credits->addPurchased($u, 100, 'topup', 'cs_1');
        Carbon::setTestNow('2026-11-20 10:00:00');
        $credits->addPurchased($u, 50, 'topup', 'cs_2');

        Carbon::setTestNow('2026-12-16 10:00:00'); // the first lot is past its date
        $this->artisan('credits:expire')->expectsOutput('Expired lots: 1')->assertSuccessful();
        $this->artisan('credits:expire')->expectsOutput('Expired lots: 0');

        $this->assertEquals(50, $this->wallet($u)->purchased_balance);
        $this->assertEquals(-100, CreditLedgerEntry::where('type', 'expire')->sole()->amount);
        $this->assertEquals(50, CreditLot::where('reference', 'cs_2')->sole()->remaining);
    }

    public function test_expiry_job_does_nothing_without_the_setting(): void
    {
        app(Settings::class)->update(['purchased_credits_expiry_months' => 1]);
        $u = User::factory()->create();
        app(CreditService::class)->addPurchased($u, 100, 'topup', 'cs_1');
        app(Settings::class)->update(['purchased_credits_expiry_months' => null]);

        Carbon::setTestNow('2027-06-01');
        $this->artisan('credits:expire')->expectsOutput('Expired lots: 0');
        $this->assertEquals(100, $this->wallet($u)->purchased_balance);
    }

    public function test_super_admin_grants_and_deducts_with_a_reason(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true, 'name' => 'Root']);
        $u = User::factory()->create();
        Sanctum::actingAs($admin);

        $this->postJson('/api/admin/credits/adjust', ['owner_type' => 'user', 'owner_id' => $u->id, 'amount' => 250, 'reason' => 'Goodwill'])
            ->assertOk()->assertJsonPath('ledger.0.type', 'adjust')->assertJsonPath('ledger.0.amount', 250)->assertJsonPath('ledger.0.meta.reason', 'Goodwill');
        $this->postJson('/api/admin/credits/adjust', ['owner_type' => 'user', 'owner_id' => $u->id, 'amount' => -300, 'reason' => 'Refund reversal'])->assertOk();

        $w = $this->wallet($u);
        $this->assertEquals(0, $w->purchased_balance);
        $this->assertEquals(-50, $w->included_balance);
        $this->assertSame('Root', CreditLedgerEntry::orderByDesc('id')->first()->meta['by_name']);

        $org = Organization::factory()->create();
        $this->postJson('/api/admin/credits/adjust', ['owner_type' => 'org', 'owner_id' => $org->id, 'amount' => 1000, 'reason' => 'Pilot'])
            ->assertOk()->assertJsonPath('wallets.0.balance', 1000);
    }

    public function test_adjust_validation_and_permissions(): void
    {
        $u = User::factory()->create();
        Sanctum::actingAs($u);
        $this->postJson('/api/admin/credits/adjust', ['owner_type' => 'user', 'owner_id' => $u->id, 'amount' => 10, 'reason' => 'x'])->assertForbidden();

        Sanctum::actingAs(User::factory()->create(['is_super_admin' => true]));
        $this->postJson('/api/admin/credits/adjust', ['owner_type' => 'user', 'owner_id' => $u->id, 'amount' => 0])
            ->assertStatus(422)->assertJsonValidationErrors(['amount', 'reason']);
    }
}
