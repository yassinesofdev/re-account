<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Http\Request;

class UserAdminController extends Controller
{
    public function __construct(private readonly AuthService $auth) {}

    public function index(Request $request)
    {
        $users = User::query()
            ->when($request->string('q')->toString(), fn ($q, $search) => $q->where(function ($q) use ($search) {
                $q->where('name', 'ilike', "%{$search}%")->orWhere('email', 'ilike', "%{$search}%");
            }))
            // Partner / Demo label filter (`none` = unlabelled).
            ->when($request->query('label'), fn ($q, $label) => $label === 'none' ? $q->whereNull('label') : $q->where('label', $label))
            ->orderByDesc('created_at')
            ->paginate(50);

        return response()->json($users);
    }

    /** PUT /api/admin/users/{user}/password — set another user's password and sign them out everywhere. */
    public function setPassword(Request $request, User $user)
    {
        abort_if($request->user()->is($user), 422, 'Change your own password from your Profile.');

        $data = $request->validate([
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $this->auth->setPasswordByAdmin($request->user(), $user, $data['password']);

        return response()->json(['message' => "Password updated; {$user->email} was signed out everywhere."]);
    }
}
