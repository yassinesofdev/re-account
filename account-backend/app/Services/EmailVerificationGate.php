<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\JsonResponse;

/**
 * A verified email is needed to open a product (handoff) and to accept an org invite
 * (Admin → Security `require_verified_email`, default on). Super admins are exempt.
 * Refusal: 403 {code: email_unverified, message, email}; the UI offers "Resend email".
 */
class EmailVerificationGate
{
    public function __construct(private readonly Settings $settings) {}

    public function blocks(User $user): bool
    {
        return $user->email_verified_at === null
            && ! $user->is_super_admin
            && (bool) $this->settings->get('require_verified_email');
    }

    public function refusal(User $user): JsonResponse
    {
        return response()->json([
            'message' => "Verify your email address to continue. We sent a link to {$user->email}.",
            'code' => 'email_unverified',
            'email' => $user->email,
        ], 403);
    }
}
