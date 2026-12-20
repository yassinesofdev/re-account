<?php

namespace App\Services\Brand;

use App\Models\Organization;
use App\Models\User;
use App\Models\UserBrand;
use App\Services\Settings;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

/**
 * The brand kit products read (owner 2026-12-03). One shape for both places:
 *   org context  → the org's settings (name, logo, colours, font, tagline, contact, RERA ORN)
 *   Personal     → the solo user's brand (Profile → My brand; empty fields fall back to the account)
 * Both also carry `person`: the signed-in user's own details (My details on the profile; any user
 * edits them, org member or not), so products read one shape everywhere.
 * Asset `url`s are public; `path` is relative to RE-Account's root, so a product server inside the
 * same network can fetch it from its RE-Account base URL instead.
 */
class BrandKit
{
    public const HEX = '/^#[0-9A-Fa-f]{6}$/';

    public function __construct(private readonly Settings $settings) {}

    /** @return array<int, array{key: string, label: string}> */
    public function fonts(): array
    {
        return array_values((array) $this->settings->get('brand_fonts'));
    }

    /** Validation rule for a font key from the settings list. */
    public function fontRule(): In
    {
        return Rule::in(array_column($this->fonts(), 'key'));
    }

    /** "What you do" choices (config/brand.php). @return array<int, array{key: string, label: string}> */
    public function professions(): array
    {
        return array_values((array) config('brand.professions', []));
    }

    /** @return array{key: string, label: string}|null */
    public function profession(?string $key): ?array
    {
        return $key ? (collect($this->professions())->firstWhere('key', $key) ?: null) : null;
    }

    /** Only this profession carries a BRN (broker card number). */
    public function isLicensed(?string $profession): bool
    {
        return $profession !== null && $profession === config('brand.licensed_profession', 'broker');
    }

    /** @return array<string, mixed> */
    public function forOrg(Organization $org, ?User $user = null): array
    {
        return $this->shape('org', $user ? $this->person($user) : null, [
            'name' => $org->name,
            'tagline' => $org->brand_tagline,
            'logo_url' => $org->logo_url,
            'photo_url' => null,
            'primary' => $org->brand_color,
            'secondary' => $org->brand_secondary_color,
            'font' => $org->brand_font,
            'phone' => $org->phone,
            'email' => $org->contact_email,
            'website' => $org->website,
            'license' => $org->orn ? ['type' => 'rera_orn', 'label' => 'RERA ORN', 'number' => $org->orn] : null,
            'profession' => null,
            'handle' => null,
            'updated_at' => $org->updated_at?->toJSON(),
        ]);
    }

    /** @return array<string, mixed> */
    public function forUser(User $user): array
    {
        $b = UserBrand::find($user->id);
        $person = $this->person($user, $b);

        return $this->shape('personal', $person, [
            'name' => $b?->display_name ?: $user->name,
            'tagline' => $b?->tagline,
            'logo_url' => $b?->logo_url,
            'photo_url' => $user->avatar_url,
            'primary' => $b?->primary_color,
            'secondary' => $b?->secondary_color,
            'font' => $b?->font,
            'phone' => $b?->phone,
            'email' => $b?->email ?: $user->email,
            'website' => $b?->website,
            'license' => $person['license'],
            'profession' => $person['profession'],
            'handle' => $person['handle'],
            'updated_at' => ($b?->updated_at ?? $user->updated_at)?->toJSON(),
        ]);
    }

    /**
     * The person's own details, the same in every place:
     * {name, photo{url, path}|null, phone, email, website, handle, profession{key, label}|null,
     *  license{type: brn, label, number, expires_on}|null}.
     * @return array<string, mixed>
     */
    public function person(User $user, ?UserBrand $b = null): array
    {
        $b ??= UserBrand::find($user->id);

        return [
            'name' => $b?->display_name ?: $user->name,
            'photo' => self::asset($user->avatar_url),
            'phone' => $b?->phone,
            'email' => $b?->email ?: $user->email,
            'website' => $b?->website,
            'handle' => $b?->handle,
            'profession' => $this->profession($b?->profession),
            // The stored BRN is kept when the person switches away from Broker, but only brokers send it.
            'license' => $b?->brn && $this->isLicensed($b->profession)
                ? ['type' => 'brn', 'label' => 'BRN', 'number' => $b->brn, 'expires_on' => $b->brn_expires_on?->toDateString()]
                : null,
        ];
    }

    /** The personal brand as stored (for the editing form). @return array<string, mixed> */
    public function userForm(User $user): array
    {
        $b = UserBrand::find($user->id);

        return [
            'display_name' => $b?->display_name, 'phone' => $b?->phone, 'email' => $b?->email, 'brn' => $b?->brn,
            'logo_url' => $b?->logo_url, 'primary_color' => $b?->primary_color, 'secondary_color' => $b?->secondary_color,
            'font' => $b?->font, 'tagline' => $b?->tagline,
            'profession' => $b?->profession, 'brn_expires_on' => $b?->brn_expires_on?->toDateString(), 'handle' => $b?->handle,
            'website' => $b?->website,
        ];
    }

    private function shape(string $context, ?array $person, array $d): array
    {
        $fonts = collect($this->fonts())->keyBy('key');
        $font = $d['font'] && $fonts->has($d['font']) ? $fonts->get($d['font']) : null;

        return [
            'context' => $context,
            'name' => $d['name'],
            'tagline' => $d['tagline'],
            'colors' => ['primary' => $d['primary'], 'secondary' => $d['secondary']],
            'font' => $font,
            'logo' => self::asset($d['logo_url']),
            'photo' => self::asset($d['photo_url']),
            'contact' => ['phone' => $d['phone'], 'email' => $d['email'], 'website' => $d['website']],
            'license' => $d['license'],
            'profession' => $d['profession'],
            'handle' => $d['handle'],
            'person' => $person,
            'updated_at' => $d['updated_at'],
        ];
    }

    /** @return array{url: string, path: ?string}|null */
    public static function asset(?string $url): ?array
    {
        if (! $url) {
            return null;
        }
        $path = parse_url($url, PHP_URL_PATH);

        return ['url' => $url, 'path' => is_string($path) && str_starts_with($path, '/storage/') ? $path : null];
    }
}
