<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\Billing\BillingService;
use App\Services\Billing\Vat;
use App\Services\Settings;
use Illuminate\Http\Request;

/**
 * Admin → Tax: VAT settings (App\Services\Billing\Vat), synced to a Stripe Tax Rate on save.
 */
class TaxAdminController extends Controller
{
    private const KEYS = ['vat_enabled', 'vat_rate', 'vat_inclusive', 'vat_label', 'vat_country', 'vat_trn'];

    public function __construct(
        private readonly Settings $settings,
        private readonly Vat $vat,
        private readonly BillingService $billing,
    ) {}

    public function show()
    {
        return response()->json($this->payload());
    }

    public function update(Request $request)
    {
        $this->settings->update($request->only(self::KEYS), $request->user()->id);

        // Push to Stripe now so a bad value (e.g. an invalid TRN) shows here, not at checkout.
        $this->vat->sync();

        return response()->json($this->payload());
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        $state = (array) ($this->settings->get('vat_stripe') ?? []);

        return [
            'vat' => $this->vat->config(),
            'stripe_configured' => $this->billing->isAvailable(),
            'stripe' => [
                'tax_rate_id' => $state['tax_rate_id'] ?? null,
                'tax_id' => $state['tax_id'] ?? null,
            ],
        ];
    }
}
