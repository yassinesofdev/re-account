<?php

namespace Tests\Feature\Brand;

use App\Models\Organization;
use App\Models\OrgMember;
use App\Models\Product;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Brand kit (owner 2026-12-03): org brand in org settings, personal brand in the profile, products read GET product/brand. */
class BrandKitTest extends TestCase
{
    use RefreshDatabase;

    private const H = ['X-Product-Secret' => 'product-secret', 'Accept' => 'application/json'];

    private User $owner;

    private User $member;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Product::factory()->create(['slug' => 're-intel']);
        $this->owner = User::factory()->create(['name' => 'Olivia Owner']);
        $this->member = User::factory()->create(['name' => 'Mia Member', 'avatar_url' => 'http://account-api.test/storage/avatars/mia.png']);
        $this->org = Organization::factory()->create(['created_by' => $this->owner->id, 'name' => 'Palm Realty']);
        OrgMember::create(['org_id' => $this->org->id, 'user_id' => $this->owner->id, 'role' => 'owner', 'joined_at' => now()]);
        OrgMember::create(['org_id' => $this->org->id, 'user_id' => $this->member->id, 'role' => 'member', 'joined_at' => now()]);
    }

    private function brand(User $u, ?Organization $org = null)
    {
        return $this->getJson('/api/product/brand?'.http_build_query(array_filter(['product' => 're-intel', 'user_id' => $u->id, 'org_id' => $org?->id])), self::H);
    }

    public function test_org_brand_comes_from_the_org_settings(): void
    {
        Sanctum::actingAs($this->owner);
        $this->putJson("/api/orgs/{$this->org->slug}", [
            'brand_color' => '#0f766e', 'brand_secondary_color' => '#f59e0b', 'brand_font' => 'montserrat', 'brand_tagline' => 'Homes on the Palm',
            'phone' => '+971 4 123 4567', 'contact_email' => 'hello@palm.ae', 'website' => 'palm.ae', 'orn' => '12345',
        ])->assertOk();

        $this->brand($this->member, $this->org)->assertOk()->assertJson([
            'context' => 'org', 'name' => 'Palm Realty', 'tagline' => 'Homes on the Palm',
            'colors' => ['primary' => '#0F766E', 'secondary' => '#F59E0B'],
            'font' => ['key' => 'montserrat', 'label' => 'Montserrat'],
            'contact' => ['phone' => '+971 4 123 4567', 'email' => 'hello@palm.ae', 'website' => 'https://palm.ae'],
            'license' => ['type' => 'rera_orn', 'label' => 'RERA ORN', 'number' => '12345'],
            'logo' => null, 'photo' => null,
        ]);
    }

    public function test_org_brand_validation_uses_the_font_setting(): void
    {
        Sanctum::actingAs($this->owner);
        $this->putJson("/api/orgs/{$this->org->slug}", ['brand_font' => 'comic-sans', 'brand_secondary_color' => 'teal'])
            ->assertStatus(422)->assertJsonValidationErrors(['brand_font', 'brand_secondary_color']);

        app(Settings::class)->update(['brand_fonts' => [['key' => 'comic-sans', 'label' => 'Comic Sans']]]);
        $this->putJson("/api/orgs/{$this->org->slug}", ['brand_font' => 'comic-sans'])->assertOk();
        $this->getJson('/api/brand/fonts')->assertOk()->assertJsonPath('fonts', [['key' => 'comic-sans', 'label' => 'Comic Sans']]);
    }

    public function test_personal_brand_falls_back_to_the_account(): void
    {
        $this->brand($this->member)->assertOk()->assertJson([
            'context' => 'personal', 'name' => 'Mia Member', 'contact' => ['email' => $this->member->email],
            'photo' => ['url' => 'http://account-api.test/storage/avatars/mia.png', 'path' => '/storage/avatars/mia.png'],
            'license' => null, 'font' => null, 'profession' => null, 'handle' => null,
        ]);
    }

    public function test_solo_user_edits_my_brand_with_logo(): void
    {
        Sanctum::actingAs($this->member);
        $this->putJson('/api/profile/brand', [
            'display_name' => 'Mia Haddad', 'phone' => '+971 50 123 4567', 'profession' => 'broker', 'brn' => '45678',
            'primary_color' => '#111827', 'secondary_color' => '#10b981', 'font' => 'inter', 'tagline' => 'Marina specialist',
        ])->assertOk()->assertJsonPath('preview.name', 'Mia Haddad')->assertJsonPath('preview.colors.secondary', '#10B981');

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        $this->post('/api/profile/brand/logo', ['logo' => UploadedFile::fake()->createWithContent('logo.png', $png)], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('preview.logo.path', fn ($p) => str_starts_with($p, '/storage/brand-logos/'));

        $this->brand($this->member)->assertOk()->assertJson([
            'context' => 'personal', 'name' => 'Mia Haddad', 'tagline' => 'Marina specialist',
            'license' => ['type' => 'brn', 'label' => 'BRN', 'number' => '45678'],
            'font' => ['key' => 'inter'], 'contact' => ['phone' => '+971 50 123 4567'],
        ]);

        $this->putJson('/api/profile/brand', ['display_name' => '', 'brn' => 'ABC'])->assertStatus(422)->assertJsonValidationErrors(['brn']);
        $this->putJson('/api/profile/brand', ['display_name' => ''])->assertOk()->assertJsonPath('preview.name', 'Mia Member');
        $this->deleteJson('/api/profile/brand/logo')->assertOk()->assertJsonPath('preview.logo', null);
    }

    public function test_profession_handle_and_broker_licence(): void
    {
        Sanctum::actingAs($this->member);
        $this->putJson('/api/profile/brand', ['profession' => 'broker', 'brn' => '45678', 'brn_expires_on' => '2027-05-31', 'handle' => '@mia.homes_dxb'])
            ->assertOk()->assertJsonPath('brand.handle', 'mia.homes_dxb')->assertJsonPath('brand.brn_expires_on', '2027-05-31')
            ->assertJsonPath('professions.0', ['key' => 'broker', 'label' => 'Broker']);

        $this->brand($this->member)->assertOk()->assertJson([
            'profession' => ['key' => 'broker', 'label' => 'Broker'], 'handle' => 'mia.homes_dxb',
            'license' => ['type' => 'brn', 'label' => 'BRN', 'number' => '45678', 'expires_on' => '2027-05-31'],
        ]);

        // Switching away keeps the stored BRN but products no longer get it.
        $this->putJson('/api/profile/brand', ['profession' => 'trainer'])->assertOk()->assertJsonPath('brand.brn', '45678')->assertJsonPath('preview.license', null);
        $this->brand($this->member)->assertOk()->assertJson(['profession' => ['key' => 'trainer', 'label' => 'Trainer'], 'license' => null]);

        // Broker again → the BRN comes back; no profession → no licence.
        $this->putJson('/api/profile/brand', ['profession' => 'broker'])->assertOk()->assertJsonPath('preview.license.number', '45678');
        $this->putJson('/api/profile/brand', ['profession' => ''])->assertOk()->assertJsonPath('preview.license', null)->assertJsonPath('preview.profession', null);

        $this->putJson('/api/profile/brand', ['profession' => 'astronaut', 'handle' => 'mia homes!', 'brn_expires_on' => '31/05/2027'])
            ->assertStatus(422)->assertJsonValidationErrors(['profession', 'handle', 'brn_expires_on']);
        $this->putJson('/api/profile/brand', ['handle' => ''])->assertOk()->assertJsonPath('brand.handle', null);

        // Org place: top-level profession and handle stay null (the org's brand).
        $this->brand($this->member, $this->org)->assertOk()->assertJson(['context' => 'org', 'profession' => null, 'handle' => null]);
    }

    public function test_org_member_edits_my_details_and_products_get_person_in_both_places(): void
    {
        Sanctum::actingAs($this->owner);
        $this->putJson("/api/orgs/{$this->org->slug}", ['brand_color' => '#0f766e', 'orn' => '12345', 'phone' => '+971 4 123 4567'])->assertOk();

        Sanctum::actingAs($this->member); // a plain member: can't edit the org brand, can edit their own details
        $this->putJson('/api/profile/brand', [
            'display_name' => 'Mia Haddad', 'phone' => '+971 50 123 4567', 'email' => 'mia@palm.ae', 'website' => 'miahomes.ae',
            'handle' => 'mia.homes', 'profession' => 'broker', 'brn' => '45678',
        ])->assertOk()->assertJsonPath('brand.website', 'https://miahomes.ae');
        $this->putJson('/api/profile/brand', ['website' => 'not a site'])->assertStatus(422)->assertJsonValidationErrors(['website']);

        $person = [
            'name' => 'Mia Haddad', 'phone' => '+971 50 123 4567', 'email' => 'mia@palm.ae', 'website' => 'https://miahomes.ae',
            'handle' => 'mia.homes', 'profession' => ['key' => 'broker', 'label' => 'Broker'],
            'photo' => ['url' => 'http://account-api.test/storage/avatars/mia.png', 'path' => '/storage/avatars/mia.png'],
            'license' => ['type' => 'brn', 'label' => 'BRN', 'number' => '45678', 'expires_on' => null],
        ];
        $this->brand($this->member, $this->org)->assertOk()->assertJson([
            'context' => 'org', 'name' => 'Palm Realty', 'colors' => ['primary' => '#0F766E'],
            'contact' => ['phone' => '+971 4 123 4567'], 'license' => ['type' => 'rera_orn', 'number' => '12345'],
            'person' => $person,
        ]);
        $this->brand($this->member)->assertOk()->assertJson(['context' => 'personal', 'person' => $person, 'contact' => ['website' => 'https://miahomes.ae']]);

        $this->putJson('/api/profile/brand', ['profession' => 'consultant'])->assertOk();
        $this->brand($this->member, $this->org)->assertOk()->assertJsonPath('person.license', null)->assertJsonPath('person.profession.key', 'consultant')
            ->assertJsonPath('license.type', 'rera_orn');
    }

    public function test_product_endpoint_auth_and_membership(): void
    {
        $outsider = User::factory()->create();
        $this->getJson('/api/product/brand?product=re-intel&user_id='.$this->member->id, ['Accept' => 'application/json'])->assertStatus(401);
        $this->getJson('/api/product/brand?product=re-intel&user_id='.$this->member->id, ['X-Product-Secret' => 'nope', 'Accept' => 'application/json'])->assertStatus(401);
        $this->brand($outsider, $this->org)->assertStatus(422)->assertJsonPath('code', 'not_org_member');
        $this->getJson('/api/product/brand?product=re-intel&user_id=nope', self::H)->assertStatus(422)->assertJsonPath('code', 'unknown_user');
    }

    public function test_members_cannot_edit_the_org_brand(): void
    {
        Sanctum::actingAs($this->member);
        $this->putJson("/api/orgs/{$this->org->slug}", ['brand_tagline' => 'x'])->assertForbidden();
    }
}
