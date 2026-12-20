<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UserBrand;
use App\Services\Brand\BrandKit;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Brand kit for signed-in people (owner 2026-12-03):
 *   GET  brand/fonts          → {fonts: [{key, label}]} (the settings list)
 *   GET  profile/brand        → {brand (stored fields), preview (what products get), fonts, professions}
 *     profession = a key from config/brand.php ("What you do"); brn + brn_expires_on only matter for
 *     brokers (kept when switching away, not sent to products); handle = social handle without @
 *   PUT  profile/brand        → same; empty fields fall back to the account (name, email)
 *   POST profile/brand/logo   (multipart `logo`) · DELETE profile/brand/logo
 * The org brand is part of the org settings (PUT orgs/{slug}: brand_secondary_color, brand_font,
 * brand_tagline + the existing logo, brand_color, phone, contact_email, website, orn).
 */
class BrandController extends Controller
{
    public function __construct(private readonly BrandKit $brand) {}

    public function fonts()
    {
        return response()->json(['fonts' => $this->brand->fonts()]);
    }

    public function show(Request $request)
    {
        return response()->json($this->payload($request));
    }

    public function update(Request $request)
    {
        if (is_string($request->input('handle'))) {
            $request->merge(['handle' => ltrim(trim($request->input('handle')), '@')]);
        }
        $website = $request->input('website');
        if (is_string($website) && trim($website) !== '' && ! preg_match('#^https?://#i', trim($website))) {
            $request->merge(['website' => 'https://'.trim($website)]);
        }
        $data = $request->validate([
            'display_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32', 'regex:/^\+?[0-9][0-9 ()\-]{5,30}$/'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'brn' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9]{1,20}$/'],
            'primary_color' => ['sometimes', 'nullable', 'regex:'.BrandKit::HEX],
            'secondary_color' => ['sometimes', 'nullable', 'regex:'.BrandKit::HEX],
            'font' => ['sometimes', 'nullable', 'string', $this->brand->fontRule()],
            'tagline' => ['sometimes', 'nullable', 'string', 'max:120'],
            'profession' => ['sometimes', 'nullable', 'string', Rule::in(array_column($this->brand->professions(), 'key'))],
            'brn_expires_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'website' => ['sometimes', 'nullable', 'url:http,https', 'max:255'],
            'handle' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9._]+$/'],
        ], [
            'handle.regex' => 'Use letters, digits, dots and underscores only, e.g. mia.homes_dxb.',
            'brn_expires_on.date_format' => 'Enter a valid date.',
            'phone.regex' => 'Enter a valid phone number, e.g. +971 50 123 4567.',
            'brn.regex' => 'The BRN (broker card number) must contain digits only.',
            'primary_color.regex' => 'Use a hex colour like #10B981.',
            'secondary_color.regex' => 'Use a hex colour like #10B981.',
        ]);
        foreach (['primary_color', 'secondary_color'] as $k) {
            if (! empty($data[$k])) {
                $data[$k] = strtoupper($data[$k]);
            }
        }
        $data = array_map(fn ($v) => is_string($v) && trim($v) === '' ? null : $v, $data);
        UserBrand::updateOrCreate(['user_id' => $request->user()->id], $data);

        return response()->json($this->payload($request));
    }

    public function uploadLogo(Request $request)
    {
        $request->validate(['logo' => ['required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048']]);
        $path = $request->file('logo')->store('brand-logos', 'public');
        UserBrand::updateOrCreate(['user_id' => $request->user()->id], ['logo_url' => asset('storage/'.$path)]);

        return response()->json($this->payload($request));
    }

    public function deleteLogo(Request $request)
    {
        UserBrand::where('user_id', $request->user()->id)->update(['logo_url' => null]);

        return response()->json($this->payload($request));
    }

    private function payload(Request $request): array
    {
        $user = $request->user();

        return ['brand' => $this->brand->userForm($user), 'preview' => $this->brand->forUser($user), 'fonts' => $this->brand->fonts(), 'professions' => $this->brand->professions()];
    }
}
