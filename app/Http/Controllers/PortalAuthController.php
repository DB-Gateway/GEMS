<?php

namespace App\Http\Controllers;

use App\Services\ModuleAccountRepository;
use App\Services\PortalAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class PortalAuthController extends Controller
{
    public function __construct(
        private ModuleAccountRepository $accounts,
        private PortalAccess $access
    ) {}

    public function create(Request $request)
    {
        if ($request->boolean('switch')) {
            $request->session()->forget(['portal.account', 'portal.pending', 'portal.verified']);
            $request->session()->regenerate();
        } elseif ($request->session()->has('portal.account')) {
            return redirect()->route('portal');
        }
        $request->session()->forget('portal.pending');

        return response()->view('auth.login')->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request)
    {
        $validator = validator($request->only('identifier', 'password'), [
            'identifier' => ['required', 'string', 'max:255'], 'password' => ['required', 'string', 'max:1024'],
        ]);
        if ($validator->fails()) {
            return back()->withErrors($validator)->withInput($request->only('identifier'));
        }
        $key = 'portal-login:'.hash('sha256', Str::lower(trim($request->string('identifier')->toString())).'|'.$request->ip());
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return back()->withErrors(['identifier' => 'Too many login attempts. Try again in '.RateLimiter::availableIn($key).' seconds.'])
                ->withInput($request->only('identifier'));
        }
        $request->session()->forget(['portal.account', 'portal.pending', 'portal.verified']);
        $result = $this->accounts->authenticate(trim($request->input('identifier')), $request->input('password'));
        if ($result['accounts'] === []) {
            RateLimiter::hit($key, 60);
            $message = $result['unavailable'] === []
                ? 'These credentials do not match an active account. Check your username or email and password.'
                : 'No active account could be verified. One or more systems are temporarily unavailable. Please try again shortly.';

            return back()->withErrors(['identifier' => $message])->withInput($request->only('identifier'));
        }
        RateLimiter::clear($key);
        $request->session()->regenerate();
        if (count($result['accounts']) === 1 && ! $result['requiresSelection']) {
            $this->signIn($request, $result['accounts'][0], $result['accounts']);

            return redirect()->route(($result['accounts'][0]['must_change_password'] ?? false) ? 'password.change' : 'portal');
        }
        $pending = [];
        foreach ($result['accounts'] as $account) {
            $pending[Str::random(40)] = $account;
        }
        $request->session()->put('portal.pending', ['accounts' => $pending, 'expires_at' => now()->timestamp + config('portal.selection_lifetime', 300)]);

        return redirect()->route('login.accounts');
    }

    public function accounts(Request $request)
    {
        $pending = $this->pending($request);
        if ($pending === null) {
            return redirect()->route('login')->with('status', 'Please sign in to choose a system.');
        }
        $accounts = [];
        foreach ($pending['accounts'] as $key => $account) {
            unset($account['credential_fingerprint'], $account['password_digest']);
            $accounts[] = array_merge($account, ['key' => $key]);
        }

        return response()->view('auth.select', compact('accounts'))->header('Cache-Control', 'no-store, private');
    }

    public function select(Request $request)
    {
        $pending = $this->pending($request);
        $key = $request->input('account');
        if ($pending === null) {
            return redirect()->route('login')->with('status', 'System selection expired. Please sign in again.');
        }
        if (! is_string($key) || ! isset($pending['accounts'][$key])) {
            throw ValidationException::withMessages(['account' => 'Select one of the verified systems.']);
        }
        $stored = $pending['accounts'][$key];
        try {
            $account = $this->accounts->find($stored['source'], $stored['id']);
        } catch (Throwable) {
            abort(503, 'That account system is temporarily unavailable. Please try again shortly.');
        }
        if (! $account || ! hash_equals($account['credential_fingerprint'], $stored['credential_fingerprint'])) {
            $request->session()->forget('portal.pending');

            return redirect()->route('login')->with('status', 'That account changed. Please sign in again.');
        }
        $this->signIn($request, $account, array_values($pending['accounts']));

        if ($account['must_change_password'] ?? false) {
            return redirect()->route('password.change');
        }

        $route = 'modules.'.$account['source'];
        if (in_array($account['source'], $this->access->allowedCardsFor($account), true)
            && Route::has($route)) {
            return redirect()->route($route);
        }

        return redirect()->route('portal');
    }

    public function destroy(Request $request)
    {
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', 'You have signed out of Gateway Property.');
    }

    private function pending(Request $request): ?array
    {
        $pending = $request->session()->get('portal.pending');
        if (! is_array($pending) || ($pending['expires_at'] ?? 0) <= now()->timestamp || empty($pending['accounts'])) {
            $request->session()->forget('portal.pending');

            return null;
        }

        return $pending;
    }

    private function signIn(Request $request, array $account, array $verifiedAccounts): void
    {
        $request->session()->forget('portal.pending');
        $request->session()->regenerate();
        $request->session()->put('portal.account', array_intersect_key($account, array_flip(['source', 'id', 'credential_fingerprint'])));
        $request->session()->put('portal.verified', array_map(
            fn (array $verified) => array_intersect_key($verified, array_flip(['source', 'id', 'credential_fingerprint'])),
            $verifiedAccounts
        ));
    }
}
