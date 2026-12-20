<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Models\OrgMember;
use App\Models\OrgMemberProduct;
use App\Models\Plan;
use App\Models\User;
use App\Services\Credits\CreditService;
use App\Services\OrgService;
use App\Services\SubscriptionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

/**
 * Local demo data for the credits UI (refuses outside APP_ENV=local): gives the user an org
 * ("Demo Realty", owner) on the free team plan, plus an optional staff member (--member), so the
 * org credits page has something to show. Platform super admins are never put in a customer org.
 * Credit amounts are NOT set here: they come from the plans' settings (Admin → Credits).
 *
 *   php artisan credits:demo demo@re-account.com --password=secret --member=staff@re-account.com
 */
class CreditsDemo extends Command
{
    protected $signature = 'credits:demo {email} {--org=Demo Realty} {--plan=team-free} {--seats=3}'
        .' {--password= : create missing users (verified) with this password}'
        .' {--member= : also add this user as an org member with a product seat}';

    protected $description = 'Local only: give a user a demo org (and a staff member) so the credits pages have data';

    public function handle(OrgService $orgs, SubscriptionService $subscriptions, CreditService $credits): int
    {
        if (! app()->environment('local')) {
            $this->error('credits:demo only runs with APP_ENV=local.');

            return self::FAILURE;
        }
        $user = $this->user($this->argument('email'), 'Demo Owner', $subscriptions);
        if (! $user) {
            $this->error('No such user (pass --password to create one).');

            return self::FAILURE;
        }
        if ($user->is_super_admin) {
            $this->error("{$user->email} is a platform super admin; super admins are kept out of customer orgs.");

            return self::FAILURE;
        }
        $plan = Plan::where('slug', $this->option('plan'))->firstOrFail();

        $org = Organization::where('created_by', $user->id)->where('name', $this->option('org'))->first()
            ?? $orgs->createOrganization($user, $this->option('org'));
        if (! $org->subscriptionFor($plan->product)) {
            $subscriptions->attachPlan($org, $plan, (int) $this->option('seats')); // the owner gets a seat
        }

        if ($this->option('member')) {
            $member = $this->user($this->option('member'), 'Sara Staff', null);
            if (! $member) {
                $this->warn('No such member user (pass --password to create one).');
            } elseif ($member->is_super_admin) {
                $this->warn("{$member->email} is a platform super admin: not added to a customer org.");
            } else {
                OrgMember::firstOrCreate(['org_id' => $org->id, 'user_id' => $member->id], ['role' => 'member', 'joined_at' => now()]);
                OrgMemberProduct::firstOrCreate(['org_id' => $org->id, 'user_id' => $member->id, 'product_id' => $plan->product_id]);
            }
        }

        $credits->grantOrg($org, $credits->cycle($org)['key']);
        $credits->grantPersonal($user, $credits->cycle($user)['key']);

        $this->info("{$org->name} (/{$org->slug}) on {$plan->slug}, {$this->option('seats')} seats. Plan credits: {$plan->included_credits} + {$plan->credits_per_seat}/seat.");

        return self::SUCCESS;
    }

    /** The user by email, created (verified, on the free personal plan) when --password is given. */
    private function user(string $email, string $name, ?SubscriptionService $subscriptions): ?User
    {
        $user = User::where('email', $email)->first();
        if ($user || ! $this->option('password')) {
            return $user;
        }
        $user = User::forceCreate([
            'name' => $name, 'email' => $email,
            'password' => Hash::make($this->option('password')), 'email_verified_at' => now(),
        ]);
        if ($subscriptions && ($free = Plan::where('slug', 'personal-free')->first())) {
            $subscriptions->attachPlan($user, $free);
        }

        return $user;
    }
}
