<?php

namespace App\Http\Middleware;

use App\Services\PortalAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequirePortalAdministrator
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(app(PortalAccess::class)->isAdministrator($request->attributes->get('portal.account')), 403,
            'Only a Gateway Property administrator can manage portal users.');

        return $next($request);
    }
}
