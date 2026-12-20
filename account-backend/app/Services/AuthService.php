<?php

namespace App\Services;

use App\Mail\EmailVerificationMail;
use App\Mail\PasswordResetMail;
use App\Models\LoginSession;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class AuthService
{
    public function __construct(
        private readonly TokenService $tokens,
        private readonly SubscriptionService $subscriptions,
        private readonly LoginSessionService $loginSessions,
    ) {}

    /**
     * Register a new user. The account is not a plan (owner 2026-11-26): a
     * new user starts with no plan, also when registering through a
     * product's sign-in flow ($product is kept for that flow's checks). They
     * buy a personal plan from the store (/dashboard) or join an org.
     */
    public function register(array $data, ?Product $product = null): User
    {
        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
        ]);

        $this->sendVerificationEmail($user);

        return $user;
    }

    public function sendVerificationEmail(User $user): void
    {
        $token = $this->tokens->issueEmailVerificationToken($user);

        Mail::to($user->email)->send(new EmailVerificationMail($user, $token));
    }

    public function verifyEmail(string $token): bool
    {
        $payload = $this->tokens->decode($token);

        if (! $payload || ($payload['purpose'] ?? null) !== 'email_verification') {
            return false;
        }

        $user = User::find($payload['user_id']);

        // The link must be for the account's current address (an email change clears verification).
        if (! $user || ! is_string($payload['email'] ?? null) || User::normalizeEmail($payload['email']) !== $user->email) {
            return false;
        }

        if (! $user->email_verified_at) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        return true;
    }

    public function sendPasswordResetLink(string $email): void
    {
        $email = User::normalizeEmail($email);
        $user = User::where('email', $email)->first();

        if (! $user) {
            return;
        }

        DB::table('password_reset_tokens')->where('email', $email)->delete();

        $plainToken = Str::random(64);

        DB::table('password_reset_tokens')->insert([
            'email' => $email,
            'token' => Hash::make($plainToken),
            'created_at' => now(),
        ]);

        Mail::to($email)->send(new PasswordResetMail($user, $plainToken));
    }

    public function resetPassword(string $email, string $token, string $password): bool
    {
        $email = User::normalizeEmail($email);
        $row = DB::table('password_reset_tokens')->where('email', $email)->first();

        if (! $row || ! Hash::check($token, $row->token)) {
            return false;
        }

        // Expired (config security.password_reset_minutes). Not diffInMinutes(): it is signed in
        // Carbon 3, so "now − earlier" is negative and the old `> 60` check never expired a link.
        if (Carbon::parse($row->created_at)->lt(now()->subMinutes((int) config('security.password_reset_minutes', 60)))) {
            DB::table('password_reset_tokens')->where('email', $email)->delete();

            return false;
        }

        $user = User::where('email', $email)->first();

        if (! $user) {
            return false;
        }

        $user->forceFill(['password' => Hash::make($password)])->save();

        DB::table('password_reset_tokens')->where('email', $email)->delete();

        // A reset signs the account out everywhere (RE-Account and products).
        $this->loginSessions->revokeAll($user, LoginSession::PASSWORD_RESET);

        return true;
    }

    /**
     * A super admin sets another user's password (testing/support). Signs the
     * user out everywhere: Sanctum tokens, DB sessions (when sessions are
     * database-backed) and the remember token. Logs an audit line, never the password.
     */
    public function setPasswordByAdmin(User $admin, User $target, string $password): void
    {
        DB::transaction(function () use ($target, $password) {
            $target->forceFill([
                'password' => Hash::make($password),
                'remember_token' => Str::random(60),
            ])->save();

            $target->tokens()->delete();

            // Products too: their sessions re-check the login session (single-session.md).
            $this->loginSessions->revokeAll($target, LoginSession::ADMIN);

            if (config('session.driver') === 'database') {
                DB::connection(config('session.connection'))
                    ->table(config('session.table', 'sessions'))
                    ->where('user_id', $target->getKey())
                    ->delete();
            }
        });

        Log::info('admin.user_password_set', [
            'admin_id' => $admin->getKey(),
            'admin_email' => $admin->email,
            'target_user_id' => $target->getKey(),
            'target_user_email' => $target->email,
            'at' => now()->toIso8601String(),
        ]);
    }
}
