<?php

namespace App\Http\Controllers;

use App\Services\ModuleAccountRepository;
use App\Services\PortalAdministration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class PortalPasswordController extends Controller
{
    public function __construct(private PortalAdministration $administration, private ModuleAccountRepository $accounts) {}

    public function edit(Request $request)
    {
        $account = $request->attributes->get('portal.account');
        if (! ($account['must_change_password'] ?? false)) {
            return redirect()->route('portal');
        }

        return view('auth.change-password', compact('account'));
    }

    public function update(Request $request)
    {
        $account = $request->attributes->get('portal.account');
        abort_unless(($account['source'] ?? null) === config('portal.central_source') && ($account['must_change_password'] ?? false), 403);
        $key = 'portal-change-password:'.hash('sha256', $account['id'].'|'.$request->ip());
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['current_password' => 'Too many password attempts. Try again in '.RateLimiter::availableIn($key).' seconds.']);
        }
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:1024'],
            'password' => ['required', 'string', 'min:12', 'max:72', 'confirmed'],
        ]);
        if (strlen($data['password']) > 72) {
            throw ValidationException::withMessages(['password' => 'Your new password must not exceed 72 bytes.']);
        }
        if (! $this->accounts->verifyPassword($account, $data['current_password'])) {
            RateLimiter::hit($key, 60);
            throw ValidationException::withMessages(['current_password' => 'Enter the temporary password you used to sign in.']);
        }
        if ($this->accounts->verifyPassword($account, $data['password'])) {
            throw ValidationException::withMessages(['password' => 'Choose a new password different from your temporary password.']);
        }
        $this->administration->connection()->transaction(function () use ($account, $data) {
            $this->administration->users()->where('id', $account['id'])->lockForUpdate()->first();
            if (! $this->accounts->verifyPassword($account, $data['current_password'])) {
                throw ValidationException::withMessages(['current_password' => 'Your account changed. Sign in again before changing your password.']);
            }
            $this->administration->users()->where('id', $account['id'])->update([
                'password' => Hash::make($data['password']), 'must_change_password' => false,
                'password_changed_at' => now(), 'updated_at' => now(), 'remember_token' => null,
            ]);
        });
        RateLimiter::clear($key);
        $updated = $this->accounts->find($account['source'], $account['id']);
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $sessionAccount = array_intersect_key($updated, array_flip(['source', 'id', 'credential_fingerprint']));
        $request->session()->put('portal.account', $sessionAccount);
        $request->session()->put('portal.verified', [$sessionAccount]);

        return redirect()->route('portal')->with('status', 'Your password has been changed. You can now use your workspace.');
    }
}
