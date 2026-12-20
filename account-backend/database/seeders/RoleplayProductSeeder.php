<?php

namespace Database\Seeders;

use App\Models\Product;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * RE-Account product `re-roleplay` (Roleplay, joined 2026-12-20; same model as Studio: org seats,
 * Personal only with a personal plan, super admins always). The description is the customer one
 * shown on the dashboard (edit it in Admin → Products; a re-seed never overwrites an edit).
 * Callback + secret per environment (env vars, local defaults).
 * Run alone: `php artisan db:seed --class=RoleplayProductSeeder`.
 */
class RoleplayProductSeeder extends Seeder
{
    public const DESCRIPTION = 'Practise real-estate sales calls with AI: simulations, reports and coaching.';

    public function run(): void
    {
        $roleplay = Product::firstOrCreate(
            ['slug' => 're-roleplay'],
            [
                'name' => 'Roleplay',
                'description' => self::DESCRIPTION,
                'redirect_url' => env('RE_ROLEPLAY_REDIRECT_URL', 'http://app.re.localsite:3757/roleplay/auth/callback'),
                'secret_key' => Hash::make(env('RE_ROLEPLAY_PRODUCT_SECRET', 're-roleplay-dev-secret-key-change-me')),
                'super_admin_only' => false,
            ],
        );
        // Roleplay opens in Personal only with a personal plan (access = super admin, org seat or plan), like Studio.
        $roleplay->personal_requires_plan = true;

        if (! $roleplay->wasRecentlyCreated) {
            if (filled($url = env('RE_ROLEPLAY_REDIRECT_URL'))) {
                $roleplay->redirect_url = $url;
            }
            if (filled($secret = env('RE_ROLEPLAY_PRODUCT_SECRET')) && ! Hash::check($secret, $roleplay->secret_key)) {
                $roleplay->secret_key = Hash::make($secret);
            }
        }
        // Admin edits win; only an empty description is filled.
        if (in_array($roleplay->description, [null, ''], true)) {
            $roleplay->description = self::DESCRIPTION;
        }

        // Tenant template: org sub-domains (env wins; never defaulted in production).
        $tenant = env('RE_ROLEPLAY_TENANT_REDIRECT_URL');
        if (filled($tenant) || (blank($roleplay->tenant_redirect_url) && ! app()->isProduction())) {
            $roleplay->tenant_redirect_url = filled($tenant) ? $tenant : 'http://{tenant}.re.localsite:3757/roleplay/auth/callback';
        }
        $roleplay->save();

        $this->command?->info('Seeded product "re-roleplay" ('.$roleplay->redirect_url.') with '
            .(filled(env('RE_ROLEPLAY_PRODUCT_SECRET')) ? 'secret key from RE_ROLEPLAY_PRODUCT_SECRET' : 'dev secret key: re-roleplay-dev-secret-key-change-me'));
    }
}
