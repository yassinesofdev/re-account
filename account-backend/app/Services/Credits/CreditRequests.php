<?php

namespace App\Services\Credits;

use App\Mail\CreditRequestMail;
use App\Models\Organization;
use App\Models\OrgMember;
use App\Models\User;
use App\Services\Settings;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

/**
 * "Request credits" (Figma-style): a member out of credits asks the org's owners and admins by
 * email. Limited per user per org per day by the setting credit_requests_per_day.
 */
class CreditRequests
{
    public function __construct(private readonly Settings $settings, private readonly CreditService $credits) {}

    /** @return array{sent: int, retry_after?: int} sent = emails sent; 0 + retry_after when limited */
    public function request(User $user, Organization $org): array
    {
        if (! OrgMember::where('org_id', $org->id)->where('user_id', $user->id)->exists()) {
            throw new CreditException('not_org_member', 'The user is not a member of this organization.');
        }

        $key = "credit-request:{$org->id}:{$user->id}";
        $max = max(1, (int) $this->settings->get('credit_requests_per_day'));
        if (RateLimiter::tooManyAttempts($key, $max)) {
            return ['sent' => 0, 'retry_after' => RateLimiter::availableIn($key)];
        }
        RateLimiter::hit($key, 86400);

        $balance = $this->credits->balance($user, $org);
        $admins = User::whereIn('id', OrgMember::where('org_id', $org->id)->whereIn('role', ['owner', 'admin'])->pluck('user_id'))
            ->where('id', '!=', $user->id)->get();
        foreach ($admins as $admin) {
            Mail::to($admin->email)->send(new CreditRequestMail($org, $user, $admin, $balance));
        }

        return ['sent' => $admins->count()];
    }
}
