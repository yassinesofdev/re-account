<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Super-admin settings (owner rule: everything is a setting). A saved row wins; otherwise
 * the default from config/credits.php or config/security.php. Values are memoised per request.
 */
class Settings
{
    /** @var array<string, mixed>|null */
    private ?array $cache = null;

    public function get(string $key): mixed
    {
        $all = $this->all();

        return $all[$key] ?? null;
    }

    /** @return array<string, mixed> every known setting, saved or default */
    public function all(): array
    {
        if ($this->cache === null) {
            $saved = Setting::query()->pluck('value', 'key')->all();
            $this->cache = array_merge($this->defaults(), array_intersect_key($saved, $this->defaults()));
        }

        return $this->cache;
    }

    /** Drop the per-request memo (e.g. to read values another instance just saved). */
    public function forget(): void
    {
        $this->cache = null;
    }

    /** @return array<string, mixed> */
    public function defaults(): array
    {
        // Credits/billing (config/credits.php) + sign-in security (config/security.php, Admin → Security).
        return array_merge((array) config('credits.defaults', []), (array) config('security.defaults', []));
    }

    public function currency(): string
    {
        return strtolower((string) $this->get('currency'));
    }

    /**
     * Validate and save some settings (partial update).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed> all settings after saving
     */
    public function update(array $input, ?string $userId = null): array
    {
        $data = Validator::make($input, self::rules())->validate();
        $data = array_intersect_key($data, $this->defaults());

        DB::transaction(function () use ($data, $userId) {
            foreach ($data as $key => $value) {
                if ($key === 'currency') {
                    $value = strtolower($value);
                }
                if ($key === 'vat_country') {
                    $value = strtoupper($value);
                }
                if ($key === 'vat_trn') {
                    $value = $value === null || trim($value) === '' ? null : preg_replace('/[\s-]+/', '', $value);
                }
                if ($key === 'included_credits_expiry') {
                    $value = ['mode' => $value['mode'], 'months' => $value['mode'] === 'months' ? (int) $value['months'] : null];
                }
                if ($key === 'credit_packs') {
                    $value = array_values(array_map(fn ($p) => ['credits' => (int) $p['credits'], 'discount_percent' => (float) ($p['discount_percent'] ?? 0)], $value));
                }
                if ($key === 'meters') {
                    $value = self::normaliseMeters($value);
                }
                Setting::updateOrCreate(['key' => $key], ['value' => $value, 'updated_by' => $userId]);
            }
        });
        $this->cache = null;

        return $this->all();
    }

    /**
     * Save a system-maintained setting (not editable through update(), e.g. `vat_stripe`).
     */
    public function putInternal(string $key, mixed $value): void
    {
        Setting::updateOrCreate(['key' => $key], ['value' => $value]);
        $this->cache = null;
    }

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'currency' => ['sometimes', 'string', 'regex:/^[A-Za-z]{3}$/'],
            'credit_price' => ['sometimes', 'numeric', 'gt:0', 'max:1000000'],
            'credits_per_price' => ['sometimes', 'numeric', 'gt:0', 'max:100000000'],
            'seat_credits_mode' => ['sometimes', Rule::in(['per_seat', 'pooled'])],
            'seat_credits_count' => ['sometimes', Rule::in(['seats_bought', 'members_assigned'])],
            'credit_period' => ['sometimes', Rule::in(['billing_date', 'calendar'])],
            'seat_increase_grant' => ['sometimes', Rule::in(['full', 'prorated', 'next_period'])],
            'included_credits_expiry' => ['sometimes', 'array'],
            'included_credits_expiry.mode' => ['required_with:included_credits_expiry', Rule::in(['month_end', 'months', 'never'])],
            'included_credits_expiry.months' => ['nullable', 'required_if:included_credits_expiry.mode,months', 'integer', 'min:1', 'max:120'],
            'purchased_credits_expiry_months' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:120'],
            'credits_enforced' => ['sometimes', 'boolean'],
            'credit_requests_per_day' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'org_deletion_enabled' => ['sometimes', 'boolean'],
            'brand_fonts' => ['sometimes', 'array', 'min:1', 'max:30'],
            'brand_fonts.*.key' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9][a-z0-9-]*$/', 'distinct'],
            'brand_fonts.*.label' => ['required', 'string', 'max:64'],
            'credit_ask_min_balance' => ['sometimes', 'numeric', 'min:-1000000', 'max:1000000'],
            'ai_rate_per_minute' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'ai_rate_per_day' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
            // Sign-in sessions (.project/plans/single-session.md).
            'max_sessions_per_user' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'session_check_seconds' => ['sometimes', 'integer', 'min:5', 'max:3600'],
            'session_fail_open_minutes' => ['sometimes', 'integer', 'min:0', 'max:1440'],
            'require_verified_email' => ['sometimes', 'boolean'],
            'account_session_days' => ['sometimes', 'integer', 'min:1', 'max:90'],
            'product_session_days' => ['sometimes', 'integer', 'min:1', 'max:90'],
            'credit_alert_thresholds' => ['sometimes', 'array', 'max:10'],
            'credit_alert_thresholds.*' => ['integer', 'min:1', 'max:100'],
            'credit_packs' => ['sometimes', 'array', 'max:20'],
            'credit_packs.*.credits' => ['required', 'integer', 'min:1', 'max:100000000'],
            'credit_packs.*.discount_percent' => ['nullable', 'numeric', 'min:0', 'max:90'],
            'meters' => ['sometimes', 'array'],
            'meters.*' => ['array'],
            'meters.*.label' => ['required', 'string', 'max:100'],
            'meters.*.product' => ['nullable', 'string', 'max:100'],
            'meters.*.prices' => ['required', 'array', 'min:1'],
            'meters.*.prices.*' => ['numeric', 'min:0', 'max:1000000'],
            // VAT (App\Services\Billing\Vat).
            'vat_enabled' => ['sometimes', 'boolean'],
            'vat_rate' => ['sometimes', 'numeric', 'gt:0', 'max:100'],
            'vat_inclusive' => ['sometimes', 'boolean'],
            'vat_label' => ['sometimes', 'string', 'min:1', 'max:30'],
            'vat_country' => ['sometimes', 'string', 'regex:/^[A-Za-z]{2}$/'],
            'vat_trn' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9 -]+$/'],
        ];
    }

    /** Keys: meter names like `ai.answer`; price keys: usage field names (`input_tokens`). */
    private static function normaliseMeters(array $meters): array
    {
        $out = [];
        foreach ($meters as $name => $m) {
            if (! preg_match('/^[a-z0-9][a-z0-9._-]{0,99}$/', (string) $name)) {
                throw ValidationException::withMessages(['meters' => "Meter name \"{$name}\" may only use a-z, 0-9, dots, dashes and underscores."]);
            }
            $prices = [];
            foreach ($m['prices'] as $field => $price) {
                if (! preg_match('/^[a-z0-9_]{1,64}$/', (string) $field)) {
                    throw ValidationException::withMessages(['meters' => "Usage field \"{$field}\" may only use a-z, 0-9 and underscores."]);
                }
                $prices[$field] = $price + 0;
            }
            $out[$name] = ['label' => $m['label'], 'product' => $m['product'] ?? null, 'prices' => $prices];
        }

        return $out;
    }
}
