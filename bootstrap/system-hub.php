<?php

namespace Getms;

use Dotenv\Dotenv;
use Illuminate\Http\Request;

final class SystemHub
{
    public static function url(Request $request): string
    {
        // Keep the current host (including LAN addresses) and any parent path
        // when the system is being served through the GETMS module router.
        if (preg_match('~^(.*)/modules/[^/]+/public$~', $request->getBaseUrl(), $matches)) {
            return $request->getSchemeAndHttpHost().$matches[1].'/';
        }

        // Standalone modules can still return to the configured portal. Read
        // its environment separately from the module's prefixed settings.
        $environment = Dotenv::createArrayBacked(dirname(__DIR__))->safeLoad();
        $portalUrl = $environment['GETMS_PORTAL_URL'] ?? $environment['APP_URL'] ?? 'http://127.0.0.1:8004';

        return rtrim($portalUrl, '/').'/';
    }
}
