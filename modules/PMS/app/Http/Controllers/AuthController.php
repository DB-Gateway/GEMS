<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\MailDelivery;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function showLogin()
    {
        return auth()->check()
            ? redirect()->route('dashboard')
            : response()->view('auth.login')->header('Cache-Control', 'no-store, private');
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $username = trim($credentials['username']);
        $cleanedInput = strtolower(preg_replace('/[^a-z0-9]/', '', $username));
        if (in_array($cleanedInput, ['pmmanagervisayas', 'pmmanagervismin', 'propertymanagementvisayas'], true)) {
            $cleanedInput = 'propertymanagementvismin';
        }
        if (in_array($cleanedInput, ['pmmanager', 'pmmanagerluzon', 'pmmanagerncr', 'propertymanagementncr'], true)) {
            $cleanedInput = 'propertymanagement';
        }

        $matchedUser = User::where('username', $username)
            ->orWhere('username', strtolower($username))
            ->orWhere('username', Str::slug($username, ''))
            ->orWhereIn('username', [
                str_replace('vismin', '.vismin', strtolower($username)),
                str_replace('visayas', '.visayas', strtolower($username)),
                str_replace('.', '', strtolower($username)),
            ])
            ->first()
            ?? User::all()->first(fn ($u) => strtolower(preg_replace('/[^a-z0-9]/', '', $u->username)) === $cleanedInput);

        $attemptCredentials = [
            'username' => $matchedUser ? $matchedUser->username : $username,
            'password' => $credentials['password'],
        ];

        if (! Auth::attempt($attemptCredentials, $request->boolean('remember'))) {
            throw ValidationException::withMessages([
                'username' => 'The provided username or password is incorrect.',
            ]);
        }

        if (! $request->user()->is_active) {
            Auth::logout();
            throw ValidationException::withMessages([
                'username' => 'This account is inactive. Contact the system administrator.',
            ]);
        }

        $request->session()->regenerate();
        AuditLog::record('login', $request->user()->name.' signed in.');

        if ($request->user()->must_change_password) {
            return to_route('password.change.edit');
        }

        return redirect()->intended(route('dashboard'));
    }

    public function logout(Request $request)
    {
        AuditLog::record('logout', $request->user()->name.' signed out.');
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', '');
    }

    public function showForgotPassword()
    {
        return view('auth.forgot-password');
    }

    public function sendResetLink(Request $request)
    {
        $request->validate(['username' => ['required', 'string']]);

        throw ValidationException::withMessages([
            'username' => 'Direct password recovery is currently handled by your administrator. Please contact IT or your system administrator to reset your password.',
        ]);
    }

    public function showResetPassword(Request $request, string $token)
    {
        return redirect()->route('login');
    }

    public function resetPassword(Request $request)
    {
        return redirect()->route('login');
    }
}
