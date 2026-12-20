<?php

namespace App\Console\Commands;

use App\Services\Credits\CreditService;
use Illuminate\Console\Command;

/** Expires credit lots past their date: bought credits (purchased_credits_expiry_months) and monthly credits in "months" mode (included_credits_expiry). */
class ExpireCredits extends Command
{
    protected $signature = 'credits:expire';

    protected $description = 'Expire bought and monthly credits past their expiry date';

    public function handle(CreditService $credits): int
    {
        $this->info('Expired lots: '.$credits->expirePurchased());

        return self::SUCCESS;
    }
}
