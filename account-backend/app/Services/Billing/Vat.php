<?php

namespace App\Services\Billing;

use App\Services\Settings;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\ApiErrorException;

/**
 * VAT on subscriptions and top-ups (.project/plans/seat-bands.md).
 *
 * Uses Stripe's manual Tax Rates, not Stripe Tax: a fixed percentage we set,
 * no tax registrations or per-transaction Stripe Tax fee, which fits one
 * platform-wide UAE VAT rate for the MVP. Settings (Admin → Tax): vat_enabled,
 * vat_rate, vat_inclusive, vat_label, vat_country, vat_trn.
 *
 * A Tax Rate's percentage and inclusive flag can't be edited in Stripe, so any
 * change creates a new Tax Rate and archives the old one; `vat_stripe` records
 * what Stripe holds. New Checkouts use the current rate; existing subscriptions
 * keep the rate they were created with. The TRN becomes an account tax ID
 * (type ae_trn for AE) passed as invoice_settings.account_tax_ids, so it is
 * printed on invoices.
 */
class Vat
{
    public function __construct(
        private readonly Settings $settings,
        private readonly StripeGateway $stripe,
        private readonly BillingService $billing,
    ) {}

    /** @return array{enabled: bool, rate: float, inclusive: bool, label: string, country: string, trn: ?string} */
    public function config(): array
    {
        $s = $this->settings;

        return [
            'enabled' => (bool) $s->get('vat_enabled'),
            'rate' => (float) $s->get('vat_rate'),
            'inclusive' => (bool) $s->get('vat_inclusive'),
            'label' => (string) ($s->get('vat_label') ?: 'VAT'),
            'country' => strtoupper((string) ($s->get('vat_country') ?: 'AE')),
            'trn' => $s->get('vat_trn') ?: null,
        ];
    }

    /**
     * What clients show: null when VAT is off.
     *
     * @return array{label: string, rate: float, inclusive: bool}|null
     */
    public function present(): ?array
    {
        $c = $this->config();

        return $c['enabled'] ? ['label' => $c['label'], 'rate' => $c['rate'], 'inclusive' => $c['inclusive']] : null;
    }

    /**
     * Tax on an amount: exclusive → added on top; inclusive → the part of the
     * amount that is tax (Stripe's maths: round(amount × r / (100 + r))).
     *
     * @return array{subtotal_cents: int, tax_cents: int, total_cents: int}
     */
    public function on(int $cents): array
    {
        $c = $this->config();

        if (! $c['enabled'] || $cents <= 0) {
            return ['subtotal_cents' => $cents, 'tax_cents' => 0, 'total_cents' => $cents];
        }

        if ($c['inclusive']) {
            $tax = (int) round($cents * $c['rate'] / (100 + $c['rate']));

            return ['subtotal_cents' => $cents, 'tax_cents' => $tax, 'total_cents' => $cents];
        }

        $tax = (int) round($cents * $c['rate'] / 100);

        return ['subtotal_cents' => $cents, 'tax_cents' => $tax, 'total_cents' => $cents + $tax];
    }

    /**
     * Stripe Tax Rate ids for new Checkouts / subscriptions / top-up line items
     * ([] when VAT is off or Stripe isn't configured).
     *
     * @return array<int, string>
     */
    public function taxRateIds(): array
    {
        return $this->config()['enabled'] && $this->billing->isAvailable()
            ? array_filter([$this->sync()['tax_rate_id'] ?? null])
            : [];
    }

    /**
     * The platform's tax ID(s) for invoice_settings.account_tax_ids ([] if none).
     *
     * @return array<int, string>
     */
    public function accountTaxIds(): array
    {
        return $this->config()['enabled'] && $this->billing->isAvailable()
            ? array_filter([$this->sync()['tax_id'] ?? null])
            : [];
    }

    /**
     * Bring Stripe in line with the settings (no-op when already in line).
     *
     * @return array<string, mixed> the stored `vat_stripe` state
     */
    public function sync(): array
    {
        $c = $this->config();
        $state = (array) ($this->settings->get('vat_stripe') ?? []);

        if (! $c['enabled'] || ! $this->billing->isAvailable()) {
            return $state;
        }

        $wanted = ['rate' => $c['rate'], 'inclusive' => $c['inclusive'], 'label' => $c['label'], 'country' => $c['country']];
        $current = array_intersect_key($state, $wanted);
        ksort($wanted);
        ksort($current);

        if (empty($state['tax_rate_id']) || $current != $wanted) {
            $old = $state['tax_rate_id'] ?? null;
            $state = [...$state, ...$wanted, 'tax_rate_id' => $this->stripe->createTaxRate([
                'display_name' => $c['label'],
                'percentage' => $c['rate'],
                'inclusive' => $c['inclusive'],
                'country' => $c['country'],
                'jurisdiction' => $c['country'],
                'tax_type' => 'vat',
            ])];
            $this->settings->putInternal('vat_stripe', $state);
            $this->quietly(fn () => $old && $this->stripe->deactivateTaxRate($old));
        }

        if (($state['trn'] ?? null) !== $c['trn']) {
            $old = $state['tax_id'] ?? null;
            $state['tax_id'] = $c['trn'] ? $this->stripe->createAccountTaxId($this->taxIdType($c['country']), $c['trn']) : null;
            $state['trn'] = $c['trn'];
            $this->settings->putInternal('vat_stripe', $state);
            $this->quietly(fn () => $old && $this->stripe->deleteTaxId($old));
        }

        return $state;
    }

    /** Stripe tax ID type for the platform's country (UAE TRN = ae_trn). */
    private function taxIdType(string $country): string
    {
        return match ($country) {
            'AE' => 'ae_trn',
            'SA' => 'sa_vat',
            'GB' => 'gb_vat',
            default => 'eu_vat',
        };
    }

    private function quietly(callable $fn): void
    {
        try {
            $fn();
        } catch (ApiErrorException $e) {
            Log::warning('Could not clean up an old Stripe tax object', ['error' => $e->getMessage()]);
        }
    }
}
