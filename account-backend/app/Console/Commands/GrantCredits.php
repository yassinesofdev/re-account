<?php

namespace App\Console\Commands;

use App\Services\Credits\CreditService;
use Illuminate\Console\Command;

/** Grants this month's included credits to every subscriber (idempotent; safe to run hourly). */
class GrantCredits extends Command
{
    protected $signature = 'credits:grant';

    protected $description = "Grant this month's included credits (org pools, seats, personal wallets)";

    public function handle(CreditService $credits): int
    {
        $r = $credits->grantAll();
        $this->info("Credits: {$r['orgs']} orgs, {$r['users']} users checked.");

        return self::SUCCESS;
    }
}
