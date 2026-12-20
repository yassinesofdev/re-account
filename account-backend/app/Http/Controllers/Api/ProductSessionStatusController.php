<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\AuthenticatesProduct;
use App\Http\Controllers\Controller;
use App\Services\LoginSessionService;
use Illuminate\Http\Request;

/**
 * POST /api/product/session-status {product, sid, org_id?} (X-Product-Secret)
 * → {active, reason, user_id}. reason: null while active, else replaced (another device signed
 * in) · logout · password_reset · password_changed · admin · admin_sign_out · suspended (user) ·
 * org_suspended (org_id given and that org is suspended; lifts on reactivation) · unknown.
 * Products cache the answer `session_check_seconds` (product/settings) per sid.
 */
class ProductSessionStatusController extends Controller
{
    use AuthenticatesProduct;

    public function __construct(private readonly LoginSessionService $sessions) {}

    public function show(Request $request)
    {
        $data = $request->validate([
            'product' => ['required', 'string'],
            'sid' => ['required', 'string', 'max:64'],
            'org_id' => ['nullable', 'string', 'max:64'],
        ]);
        $this->product($request, $data['product']);

        return response()->json($this->sessions->status($data['sid'], $data['org_id'] ?? null));
    }
}
