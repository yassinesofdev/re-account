<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\AuthenticatesProduct;
use App\Http\Controllers\Controller;
use App\Models\LoginSession;
use App\Services\LoginSessionService;
use App\Services\Places;
use Illuminate\Http\Request;

/**
 * Product server-to-server (X-Product-Secret), sign-in redesign 2026-11-29:
 *   POST product/places {product, sid} → {places: [...]} (App\Services\Places::for) for the
 *        sid's user; 401 {code: session_ended} when the sid isn't active. Feeds the product's
 *        "Switch to…" menu.
 *   POST product/logout {product, sid} → {message}. Logging out of a product logs out of
 *        RE-Account too (revokes the sid: RE-Account's cookie session and every product end).
 */
class ProductPlacesController extends Controller
{
    use AuthenticatesProduct;

    public function __construct(private readonly LoginSessionService $sessions) {}

    public function places(Request $request, Places $places)
    {
        $data = $request->validate(['product' => ['required', 'string'], 'sid' => ['required', 'string', 'max:64']]);
        $product = $this->product($request, $data['product']);

        $session = $this->sessions->find($data['sid']);
        $status = $this->sessions->status($data['sid']);
        if (! $session || ! $status['active']) {
            return response()->json(['message' => 'Session ended.', 'code' => 'session_ended'], 401);
        }

        return response()->json(['places' => $places->for($session->user, $product)]);
    }

    public function logout(Request $request)
    {
        $data = $request->validate(['product' => ['required', 'string'], 'sid' => ['required', 'string', 'max:64']]);
        $this->product($request, $data['product']);
        $this->sessions->revoke($data['sid'], LoginSession::LOGOUT);

        return response()->json(['message' => 'Signed out everywhere.']);
    }
}
