<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class GetmsSsoController extends Controller
{
    public function __invoke(Request $request, string $ticket): RedirectResponse
    {
        require_once dirname(base_path(), 2).'/bootstrap/portal-handoff.php';

        $handoff = \Getms\PortalHandoff::consume($ticket, 'pms');
        abort_unless($handoff !== null, 403, 'This Gateway Property link has expired. Open the system again from Gateway Property.');

        $user = User::query()->find($handoff['user_id']);
        abort_unless(
            $user && $user->is_active
                && hash_equals($handoff['password_digest'], hash('sha256', (string) $user->getAuthPassword())),
            403,
            'This account is unavailable. Sign in to Gateway Property again.'
        );

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        AuditLog::record('login', $user->name.' signed in from Gateway Property.');

        $response = $user->must_change_password
            ? to_route('password.change.edit')
            : to_route('dashboard');
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
