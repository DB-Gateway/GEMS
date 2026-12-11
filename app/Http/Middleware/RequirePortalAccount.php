<?php

namespace App\Http\Middleware;

use App\Services\ModuleAccountRepository;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class RequirePortalAccount
{
    public function __construct(private ModuleAccountRepository $accounts) {}

    public function handle(Request $request, Closure $next): Response
    {
        $stored = $request->session()->get('portal.account');
        if (! is_array($stored)) {
            return redirect()->route('login');
        }
        try {
            $account = $this->accounts->find($stored['source'] ?? '', $stored['id'] ?? '');
        } catch (Throwable) {
            abort(503, 'Your account system is temporarily unavailable. Please try again shortly.');
        }
        if (! $account || ! hash_equals($account['credential_fingerprint'], (string) ($stored['credential_fingerprint'] ?? ''))) {
            $request->session()->forget(['portal.account', 'portal.pending', 'portal.verified']);
            $request->session()->regenerate();

            return redirect()->route('login')->with('status', 'Your account changed or is inactive. Please sign in again.');
        }
        $request->attributes->set('portal.account', $account);
        if (($account['must_change_password'] ?? false) && ! $request->routeIs('password.change', 'password.update')) {
            return redirect()->route('password.change')->withHeaders(['Cache-Control' => 'no-store, private']);
        }
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
