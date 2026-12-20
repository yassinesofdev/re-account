<?php

namespace Tests\Feature\Credits;

use App\Mail\CreditAlertMail;
use App\Models\Organization;
use App\Models\OrgMember;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Usage alerts at the configured thresholds, once per credit month. */
class CreditAlertsTest extends TestCase
{
    use RefreshDatabase;

    private const H = ['X-Product-Secret' => 'product-secret', 'Accept' => 'application/json'];

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-15 10:00:00');
        Mail::fake();
        $this->product = Product::factory()->create(['slug' => 're-intel']);
        app(Settings::class)->update([
            'credit_period' => 'calendar',
            'meters' => ['ai.answer' => ['label' => 'AI', 'product' => 're-intel', 'prices' => ['output_tokens' => 50]]],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function solo(int $credits): User
    {
        $u = User::factory()->create();
        $plan = Plan::factory()->for($this->product)->create(['included_credits' => $credits]);
        Subscription::factory()->create(['subscribable_type' => User::class, 'subscribable_id' => $u->id, 'plan_id' => $plan->id]);

        return $u;
    }

    private function spend(User $u, ?Organization $org, int $credits, string $key): void
    {
        // 1 credit = 200 output tokens at $50/M and $1 = 100 credits.
        $this->postJson('/api/product/credits/usage', array_filter(['product' => 're-intel', 'user_id' => $u->id, 'org_id' => $org?->id, 'meter' => 'ai.answer', 'usage' => ['output_tokens' => $credits * 200], 'idempotency_key' => $key]), self::H)->assertCreated();
    }

    public function test_solo_user_gets_each_threshold_once_per_month(): void
    {
        $u = $this->solo(100);
        $this->spend($u, null, 50, 'a');
        Mail::assertNothingSent();

        $this->spend($u, null, 30, 'b'); // 80%
        Mail::assertSent(CreditAlertMail::class, fn ($m) => $m->hasTo($u->email) && $m->threshold === 80 && $m->orgName === null);
        $this->spend($u, null, 5, 'c'); // still 85%: no repeat
        Mail::assertSent(CreditAlertMail::class, 1);

        $this->spend($u, null, 20, 'd'); // used up
        Mail::assertSent(CreditAlertMail::class, fn ($m) => $m->threshold === 100);
        Mail::assertSent(CreditAlertMail::class, 2);

        // A new month: alerts can go again.
        Carbon::setTestNow('2026-12-02 10:00:00');
        $this->spend($u, null, 90, 'e'); // 90 of the new 100 (debt of 5 carried: 95 left before) → over 80%
        Mail::assertSent(CreditAlertMail::class, 3);
    }

    public function test_crossing_several_thresholds_at_once_sends_one_email(): void
    {
        $u = $this->solo(100);
        $this->spend($u, null, 120, 'a');
        Mail::assertSent(CreditAlertMail::class, 1);
        Mail::assertSent(CreditAlertMail::class, fn ($m) => $m->threshold === 100);
    }

    public function test_org_alerts_go_to_owners_and_admins(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $member = User::factory()->create();
        $org = Organization::factory()->create(['created_by' => $owner->id]);
        foreach (['owner' => $owner, 'admin' => $admin, 'member' => $member] as $role => $u) {
            OrgMember::create(['org_id' => $org->id, 'user_id' => $u->id, 'role' => $role, 'joined_at' => now()]);
        }
        $plan = Plan::factory()->for($this->product)->organization()->create(['included_credits' => 100]);
        Subscription::factory()->create(['subscribable_type' => Organization::class, 'subscribable_id' => $org->id, 'plan_id' => $plan->id, 'quantity' => 2]);

        $this->spend($member, $org, 85, 'a');
        Mail::assertSent(CreditAlertMail::class, 2);
        Mail::assertSent(CreditAlertMail::class, fn ($m) => $m->hasTo($owner->email) && $m->orgName === $org->name && str_contains($m->creditsUrl, "/orgs/{$org->slug}/credits"));
        Mail::assertNotSent(CreditAlertMail::class, fn ($m) => $m->hasTo($member->email));
    }

    public function test_thresholds_are_a_setting(): void
    {
        app(Settings::class)->update(['credit_alert_thresholds' => [50]]);
        $u = $this->solo(100);
        $this->spend($u, null, 60, 'a');
        Mail::assertSent(CreditAlertMail::class, fn ($m) => $m->threshold === 50);

        app(Settings::class)->update(['credit_alert_thresholds' => []]);
        $v = $this->solo(100);
        $this->spend($v, null, 100, 'b');
        Mail::assertSent(CreditAlertMail::class, 1);
    }

    public function test_the_mail_renders(): void
    {
        $html = (new CreditAlertMail('Sam', 'Acme', 80, 20.5, '2026-12-01T00:00:00Z', 'http://x/orgs/acme/credits'))->render();
        $this->assertStringContainsString('Acme has used 80%', $html);
        $this->assertStringContainsString('Dec 1, 2026', $html);
    }
}
