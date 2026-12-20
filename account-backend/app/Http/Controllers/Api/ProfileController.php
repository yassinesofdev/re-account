<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\EmailChangedMail;
use App\Models\LoginSession;
use App\Models\User;
use App\Services\AuthService;
use App\Services\LoginSessionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProfileController extends Controller
{
    public function __construct(private readonly AuthService $auth) {}

    public function update(Request $request)
    {
        $user = $request->user();

        if (is_string($request->input('email'))) {
            $request->merge(['email' => User::normalizeEmail($request->input('email'))]);
        }
        $changingEmail = $request->filled('email') && $request->input('email') !== $user->email;

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'timezone' => ['sometimes', 'string', 'timezone'],
            'email' => ['sometimes', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            // Changing the email or the password needs the current password.
            'current_password' => [$changingEmail ? 'required' : 'required_with:password', 'string'],
            'password' => ['sometimes', 'string', 'min:8', 'confirmed'],
        ]);

        if (isset($data['password']) || $changingEmail) {
            if (! Hash::check($data['current_password'], $user->password)) {
                throw ValidationException::withMessages([
                    'current_password' => ['The current password is incorrect.'],
                ]);
            }
        }
        if (isset($data['password'])) {
            $data['password'] = Hash::make($data['password']);
        }

        unset($data['current_password']);
        $oldEmail = $user->email;

        $user->fill($data);
        // A new address is unverified until its link is clicked (the old address's link stops working).
        if ($changingEmail) {
            $user->email_verified_at = null;
        }
        $user->save();

        if ($changingEmail) {
            $this->auth->sendVerificationEmail($user);
            Mail::to($oldEmail)->send(new EmailChangedMail($user, $oldEmail, $user->email));
        }

        // A new password signs out the user's other sign-ins (this one stays).
        if (isset($data['password'])) {
            app(LoginSessionService::class)->revokeAll(
                $user, LoginSession::PASSWORD_CHANGED,
                $request->hasSession() ? $request->session()->get(LoginSessionService::SESSION_KEY) : null,
            );
        }

        return response()->json(['user' => $user->fresh()]);
    }

    public function uploadAvatar(Request $request)
    {
        $request->validate([
            'avatar' => ['required', 'image', 'max:2048'],
        ]);

        $path = $request->file('avatar')->store('avatars', 'public');

        $user = $request->user();
        $user->forceFill(['avatar_url' => asset('storage/'.$path)])->save();

        return response()->json(['user' => $user->fresh()]);
    }
}
