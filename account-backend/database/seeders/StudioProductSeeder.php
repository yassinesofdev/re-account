<?php

namespace Database\Seeders;

use App\Models\Product;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * RE-Account product `re-studio` (Studio). Open to customers since 2026-12-03 (was super admins
 * only); the description is the customer one shown on the dashboard (owner 2026-12-04; edit it in
 * Admin → Products, a re-seed only replaces the old prototype text). Callback + secret per
 * environment (env vars, local defaults). Run alone: `php artisan db:seed --class=StudioProductSeeder`.
 */
class StudioProductSeeder extends Seeder
{
    public const DESCRIPTION = 'Make videos from DLD data: data reels and map explainers.';

    private const OLD_DESCRIPTION = 'Map videos from DLD data (prototype, super admins only).';

    public function run(): void
    {
        $studio = Product::firstOrCreate(
            ['slug' => 're-studio'],
            [
                'name' => 'Studio',
                'description' => self::DESCRIPTION,
                'redirect_url' => env('RE_STUDIO_REDIRECT_URL', 'http://app.re.localsite:3744/studio/auth/callback'),
                'secret_key' => Hash::make(env('RE_STUDIO_PRODUCT_SECRET', 're-studio-dev-secret-key-change-me')),
                'super_admin_only' => false,
            ],
        );
        // Studio opens in Personal only with a personal plan (access = super admin, org seat or plan).
        $studio->personal_requires_plan = true;

        if (! $studio->wasRecentlyCreated) {
            if (filled($url = env('RE_STUDIO_REDIRECT_URL'))) {
                $studio->redirect_url = $url;
            }
            if (filled($secret = env('RE_STUDIO_PRODUCT_SECRET')) && ! Hash::check($secret, $studio->secret_key)) {
                $studio->secret_key = Hash::make($secret);
            }
        }
        // Admin edits win; only the old prototype wording is replaced.
        if (in_array($studio->description, [null, '', self::OLD_DESCRIPTION], true)) {
            $studio->description = self::DESCRIPTION;
        }

        // Tenant template for when Studio opens to orgs (env wins; never defaulted in production).
        $tenant = env('RE_STUDIO_TENANT_REDIRECT_URL');
        if (filled($tenant) || (blank($studio->tenant_redirect_url) && ! app()->isProduction())) {
            $studio->tenant_redirect_url = filled($tenant) ? $tenant : 'http://{tenant}.re.localsite:3744/studio/auth/callback';
        }
        $studio->save();

        $this->command?->info('Seeded product "re-studio" ('.$studio->redirect_url.') with '
            .(filled(env('RE_STUDIO_PRODUCT_SECRET')) ? 'secret key from RE_STUDIO_PRODUCT_SECRET' : 'dev secret key: re-studio-dev-secret-key-change-me'));
    }
}
