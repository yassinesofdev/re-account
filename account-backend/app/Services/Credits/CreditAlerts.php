<?php

namespace App\Services\Credits;

use App\Mail\CreditAlertMail;
use App\Models\CreditLedgerEntry;
use App\Models\CreditWallet;
use App\Models\Organization;
use App\Models\OrgMember;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Usage alerts at the thresholds in the setting credit_alert_thresholds (% of the credit month's
 * available credits: used ÷ (used + what is left), all org wallets together, or the solo wallet).
 * Org alerts go to owners and admins, solo alerts to the user; each threshold once per credit
 * month (table credit_alerts). If several thresholds are crossed at once, one email (the highest).
 * Sent synchronously (no queue worker needed); a mail failure never fails the usage report.
 */
class CreditAlerts
{
    public function __construct(private readonly Settings $settings, private readonly CreditService $credits) {}

    public function check(Organization|User $owner): void
    {
        try {
            $this->run($owner);
        } catch (Throwable $e) {
            Log::warning('Credit alert check failed', ['error' => $e->getMessage()]);
        }
    }

    private function run(Organization|User $owner): void
    {
        // Orgs use their own thresholds (org credits page), solo users the platform default.
        $source = $owner instanceof Organization ? $this->credits->orgSettings($owner)['alert_thresholds'] : $this->credits->userSettings($owner)['alert_thresholds'];
        $thresholds = collect($source)->map(fn ($t) => (int) $t)->filter(fn ($t) => $t > 0)->unique()->sort()->values();
        if ($thresholds->isEmpty()) {
            return;
        }
        $isOrg = $owner instanceof Organization;
        $cycle = $this->credits->cycle($owner);
        $wallets = $isOrg
            ? CreditWallet::where('org_id', $owner->id)->whereIn('kind', [CreditWallet::ORG, CreditWallet::SEAT])->get()
            : CreditWallet::where('kind', CreditWallet::PERSONAL)->where('user_id', $owner->id)->get();
        if ($wallets->isEmpty()) {
            return;
        }
        $used = -(float) CreditLedgerEntry::whereIn('wallet_id', $wallets->pluck('id'))->where('type', 'usage')->where('created_at', '>=', $cycle['start'])->sum('amount');
        if ($used <= 0) {
            return;
        }
        $left = (float) $wallets->sum(fn (CreditWallet $w) => $w->total());
        $pct = $left <= 0 ? 100 : (int) floor($used / ($used + $left) * 100);

        $crossed = $thresholds->filter(fn ($t) => $pct >= $t);
        if ($crossed->isEmpty()) {
            return;
        }
        $ownerKey = $isOrg ? "org:{$owner->id}" : "user:{$owner->id}";
        $already = DB::table('credit_alerts')->where('owner_key', $ownerKey)->where('period', $cycle['key'])->pluck('threshold')->map(fn ($t) => (int) $t)->all();
        $new = $crossed->reject(fn ($t) => in_array($t, $already, true));
        if ($new->isEmpty()) {
            return;
        }

        $recipients = $isOrg
            ? User::whereIn('id', OrgMember::where('org_id', $owner->id)->whereIn('role', ['owner', 'admin'])->pluck('user_id'))->get()
            : collect([$owner]);
        try {
            foreach ($new as $t) {
                DB::table('credit_alerts')->insert(['owner_key' => $ownerKey, 'period' => $cycle['key'], 'threshold' => $t, 'recipients' => $recipients->count(), 'created_at' => now()]);
            }
        } catch (QueryException) {
            return; // a parallel check already sent it
        }

        $url = rtrim((string) config('app.frontend_url'), '/').($isOrg ? "/orgs/{$owner->slug}/credits" : '/profile');
        foreach ($recipients as $r) {
            Mail::to($r->email)->send(new CreditAlertMail($r->name, $isOrg ? $owner->name : null, (int) $new->max(), max(0, $left), $cycle['resets_at']->toJSON(), $url));
        }
    }
}
