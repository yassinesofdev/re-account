<?php

/*
| Defaults for the super-admin settings (table `settings`, edited in Admin → Credits).
| These are placeholders: a saved setting always wins. Nothing here is read directly by
| the credits code; it goes through App\Services\Settings.
*/

return [
    'defaults' => [
        // Currency for credits and subscriptions (ISO 4217, lowercase as Stripe uses it).
        'currency' => strtolower((string) env('STRIPE_CURRENCY', 'usd')),

        // The credit "feel": `credit_price` (in currency units) buys `credits_per_price` credits.
        'credit_price' => 1,
        'credits_per_price' => 100,

        // per_seat: each member's own monthly allowance (Figma); pooled: seat credits go to the org pool.
        'seat_credits_mode' => 'per_seat',

        // Seat credits count seats_bought (the subscription quantity) or members_assigned.
        'seat_credits_count' => 'seats_bought',

        // Seats bought mid-month (seats_bought mode): full = grant the new seats' credits now in full
        // (GitHub's documented behaviour), prorated = for the rest of the month, next_period = wait.
        // Seat removals never take credits back; the pool is smaller from the next month.
        'seat_increase_grant' => 'full',

        // The credit month: billing_date (monthly from each subscription's billing date) or calendar (the 1st, UTC).
        'credit_period' => 'billing_date',

        // Monthly (included) credits from plans and seats: month_end = unused ones expire when the
        // credit month ends; months = each grant expires `months` months after it was added; never =
        // they carry over.
        'included_credits_expiry' => ['mode' => 'month_end', 'months' => null],

        // Usage alert emails at these % of the credit month's available credits (org: owners + admins;
        // solo: the user). Each once per credit month.
        'credit_alert_thresholds' => [80, 100],

        // Top-up packs (Stripe Checkout, one-off). Price = credits at the credit price above, minus the
        // pack's discount %.
        'credit_packs' => [
            ['credits' => 1000, 'discount_percent' => 0],
            ['credits' => 5000, 'discount_percent' => 5],
            ['credits' => 20000, 'discount_percent' => 10],
        ],

        // Purchased credits expire after N months; null = never (top-ups come in phase 2).
        'purchased_credits_expiry_months' => null,

        // Products block asking at a balance <= 0 only when this is on (phase 1: shadow mode).
        'credits_enforced' => false,

        // "Request credits" emails to org owners/admins: per member per org per day.
        'credit_requests_per_day' => 1,

        // May org owners delete their organization? Off for now (owner 2026-12-03): the endpoint
        // answers 403 and the Danger zone is hidden. The code path is kept for when it comes back.
        'org_deletion_enabled' => false,

        // Brand kit (owner 2026-12-03): fonts people can pick for their brand (org Settings →
        // Brand, Profile → My brand). Products map the key to the font file they render with.
        'brand_fonts' => [
            ['key' => 'plus-jakarta-sans', 'label' => 'Plus Jakarta Sans'],
            ['key' => 'inter', 'label' => 'Inter'],
            ['key' => 'dm-sans', 'label' => 'DM Sans'],
            ['key' => 'montserrat', 'label' => 'Montserrat'],
            ['key' => 'playfair-display', 'label' => 'Playfair Display'],
            ['key' => 'cairo', 'label' => 'Cairo (Arabic + Latin)'],
        ],

        // Post-paid asking (owner 2026-11-23): a person may ask while their available balance is
        // above this; the answer's cost is deducted afterwards and may go below zero.
        'credit_ask_min_balance' => 0,

        // AI questions per user (read by Intelligence via the product API).
        'ai_rate_per_minute' => 6,
        'ai_rate_per_day' => 100,

        // Meters: how product usage converts to money (then credits via the feel above).
        // prices = price (currency units) per 1 million of each usage field.
        'meters' => [
            'ai.answer' => [
                'label' => 'AI answer',
                'product' => 're-intel',
                'prices' => [
                    'input_tokens' => 9,
                    'output_tokens' => 45,
                    'cache_read_input_tokens' => 0.9,
                    'cache_creation_input_tokens' => 11.25,
                ],
            ],
            // Studio AI (writer, Director, captions…; owner 2026-12-04): priced like ai.answer for now.
            // A saved meters row gets it once from migration 2026_12_04_000001 (admin edits kept).
            'studio.ai' => [
                'label' => 'Studio AI',
                'product' => 're-studio',
                'prices' => [
                    'input_tokens' => 9,
                    'output_tokens' => 45,
                    'cache_read_input_tokens' => 0.9,
                    'cache_creation_input_tokens' => 11.25,
                ],
            ],
            // Studio AI narrator (owner 2026-12-06): Amazon Polly characters, priced 3× Polly's list
            // price like the AI meters (generative $30, neural $16 per 1M characters). Added to a
            // saved meters row once by migration 2026_12_06_000001 (admin edits kept).
            'studio.voice' => [
                'label' => 'Studio AI narrator',
                'product' => 're-studio',
                'prices' => [
                    'generative_characters' => 90,
                    'neural_characters' => 48,
                ],
            ],
            // Roleplay AI (owner 2026-12-20, priced 3× list like the Studio meters): Claude tokens
            // (reports, scorecards, builder, brochure/script readers, Ask the academy, question drafts)
            // like studio.ai; the in-call hint model ($0.10/$0.50), embeddings ($0.02) per 1M tokens;
            // transcription $0.006 per audio minute. Added to a saved meters row once by migration
            // 2026_12_20_000001 (admin edits kept).
            'roleplay.ai' => [
                'label' => 'Roleplay AI',
                'product' => 're-roleplay',
                'prices' => [
                    'input_tokens' => 9,
                    'output_tokens' => 45,
                    'hint_input_tokens' => 0.3,
                    'hint_output_tokens' => 1.5,
                    'embedding_tokens' => 0.06,
                    'transcribe_seconds' => 300,
                ],
            ],
            // Roleplay voice calls (owner 2026-12-20, 3× list): practice calls on the ElevenLabs agent
            // ($0.10/min) or OpenAI Realtime ($0.30/min, also the coach), per 1M seconds.
            'roleplay.voice' => [
                'label' => 'Roleplay voice calls',
                'product' => 're-roleplay',
                'prices' => [
                    'elevenlabs_seconds' => 5000,
                    'realtime_seconds' => 15000,
                ],
            ],
        ],

        // VAT (.project/plans/seat-bands.md, Admin → Tax). A manual Stripe Tax Rate is created
        // from these (a new one whenever they change) and applied to subscriptions and top-ups.
        // vat_inclusive: prices already include VAT (else it's added on top).
        // vat_trn: the platform's tax registration number, shown on Stripe invoices (UAE: ae_trn).
        'vat_enabled' => false,
        'vat_rate' => 5,
        'vat_inclusive' => false,
        'vat_label' => 'VAT',
        'vat_country' => 'AE',
        'vat_trn' => null,
        // Internal (not editable): what was last pushed to Stripe.
        'vat_stripe' => null,
    ],
];
