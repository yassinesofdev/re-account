<?php

/*
 * Personal brand (Profile → My brand). "What you do": one choice, stored as the key; labels shown
 * in RE-Account and sent to products (GET product/brand → profession{key, label}). Only `broker`
 * asks for the BRN (DLD broker card) and sends it to products as the licence.
 */
return [
    'professions' => [
        ['key' => 'broker', 'label' => 'Broker'],
        ['key' => 'consultant', 'label' => 'Consultant'],
        ['key' => 'investor', 'label' => 'Investor'],
        ['key' => 'trainer', 'label' => 'Trainer'],
        ['key' => 'developer', 'label' => 'Developer'],
        ['key' => 'other', 'label' => 'Other'],
    ],

    // The profession that carries a BRN (broker card number).
    'licensed_profession' => 'broker',
];
