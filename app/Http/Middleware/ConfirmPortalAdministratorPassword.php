<?php

namespace App\Http\Middleware;

use App\Services\ModuleAccountRepository;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class ConfirmPortalAdministratorPassword
{
    public function handle(Request $request, Closure $next): Response
    {
        $account = $request->attributes->get('portal.account');
        $key = 'portal-admin-password:'.hash('sha256', $account['source'].'|'.$account['id'].'|'.$request->ip());
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['admin_password' => 'Too many password attempts. Try again in '.RateLimiter::availableIn($key).' seconds.']);
        }

        $password = $request->input('admin_password');
        if (! is_string($password) || $password === '' || strlen($password) > 1024
            || ! app(ModuleAccountRepository::class)->verifyPassword($account, $password)) {
            RateLimiter::hit($key, 60);
            throw ValidationException::withMessages(['admin_password' => 'Enter your current administrator password to confirm this action.']);
        }

        RateLimiter::clear($key);

        // Confirmation is checked on every request; no reusable unlock is stored.
        return $next($request);
    }
}
