<?php

namespace App\Http\Controllers;

use App\Services\PortalAccess;
use App\Services\PortalModuleAccounts;
use Getms\PortalHandoff;
use Illuminate\Http\Request;

class PortalController extends Controller
{
    public function __construct(
        private PortalAccess $access,
        private PortalModuleAccounts $moduleAccounts
    ) {}

    public function index(Request $request)
    {
        $account = $request->attributes->get('portal.account');
        $modules = array_intersect_key(config('portal.cards'), array_flip($this->access->allowedCardsFor($account)));
        foreach ($modules as $slug => &$module) {
            $nativeSource = $this->access->sourceForCard($slug);
            $native = $nativeSource ? $this->verifiedNativeAccount($request, $nativeSource) : null;
            if (! $native || ! $this->access->nativeSupportsCard($native, $slug)) {
                unset($modules[$slug]);

                continue;
            }
            $module['url'] = ! empty($module['module']) || ! empty($module['url']) || ! empty($module['download'])
                ? route('modules.'.$slug) : null;
        }
        unset($module);

        return view('welcome', compact('account', 'modules'));
    }

    public function launch(Request $request, string $slug)
    {
        $this->authorizeCard($request, $slug);
        $card = config('portal.cards.'.$slug);
        if (! empty($card['download'])) {
            $account = $request->attributes->get('portal.account');
            $available = is_file($card['download']);
            $native = $this->verifiedNativeAccount($request, $card['mobile_source']);
            $connected = $native !== null && $this->mobileAccountSupported($slug, $native);
            $unsupported = $native !== null && ! $connected;
            $metadataPath = storage_path('app/mobile/'.$slug.'.json');
            $metadata = is_file($metadataPath) ? json_decode(file_get_contents($metadataPath), true) : [];
            $apiUrl = $metadata['api_url'] ?? null;

            return view('mobile', compact('account', 'card', 'slug', 'available', 'connected', 'unsupported', 'apiUrl'));
        }
        if (empty($card['module'])) {
            abort_unless(! empty($card['url']), 503, 'This app launch link has not been configured.');

            return redirect()->away($card['url']);
        }
        $native = $this->verifiedNativeAccount($request, $slug);
        abort_unless($native, 403, 'This module has not been assigned to your account.');
        require_once base_path('bootstrap/portal-handoff.php');
        $ticket = PortalHandoff::issue($slug, $native['id'], $native['password_digest']);
        $target = $this->moduleDestination($request, $card).'/getms-sso/'.$ticket;

        return redirect()->away($target)->withHeaders(['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer']);
    }

    public function openMobile(Request $request, string $slug)
    {
        $this->authorizeCard($request, $slug);
        $card = config('portal.cards.'.$slug);
        abort_unless(! empty($card['mobile_source']) && ! empty($card['deep_link']), 404);
        $native = $this->verifiedNativeAccount($request, $card['mobile_source']);
        abort_unless($native, 403, 'This module has not been assigned to your account.');
        abort_unless($this->mobileAccountSupported($slug, $native), 403, 'This native account cannot use the mobile app.');
        require_once base_path('bootstrap/portal-handoff.php');
        $ticket = PortalHandoff::issue($slug, $native['id'], $native['password_digest'], 180);

        return redirect()->away(sprintf($card['deep_link'], $ticket))
            ->withHeaders(['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer']);
    }

    private function moduleDestination(Request $request, array $card): string
    {
        if (! empty($card['url'])) {
            $url = $card['url'];
            $configuredPortal = parse_url(config('app.url'));
            $configuredModule = parse_url($url);
            if (($configuredPortal['host'] ?? null) === ($configuredModule['host'] ?? null)
                && ($configuredPortal['port'] ?? null) === ($configuredModule['port'] ?? null)) {
                $url = $request->getSchemeAndHttpHost().($configuredModule['path'] ?? '/');
            }

            return rtrim($url, '/');
        }
        $module = config('modules.'.$card['module']);
        $base = rawurldecode($request->getBaseUrl());
        $projectPath = $base === '' ? '' : str_replace('\\', '/', dirname($base));
        $target = $request->getSchemeAndHttpHost().rtrim($projectPath, '/').'/modules/'.$module['folder'].'/public/';

        return rtrim($target, '/');
    }

    public function download(Request $request, string $slug)
    {
        $this->authorizeCard($request, $slug);
        $card = config('portal.cards.'.$slug);
        abort_unless(! empty($card['download']) && is_file($card['download']), 404, 'The Android download is not available yet.');

        return response()->download($card['download'], $slug.'.apk', ['Content-Type' => 'application/vnd.android.package-archive']);
    }

    private function authorizeCard(Request $request, string $slug): void
    {
        abort_unless(is_array(config('portal.cards.'.$slug)), 404);
        $account = $request->attributes->get('portal.account');
        abort_unless(in_array($slug, $this->access->allowedCardsFor($account), true), 403, 'Your selected account does not have access to this system.');
    }

    private function mobileAccountSupported(string $slug, array $native): bool
    {
        return $slug !== 'pdi-mobile'
            || in_array($native['user_type'], ['PICKUP PERSONNEL', 'SECURITY OIC', 'SECURITY GUARD'], true);
    }

    private function verifiedNativeAccount(Request $request, string $source): ?array
    {
        $selected = $request->attributes->get('portal.account');
        if ($selected['source'] === config('portal.central_source')) {
            return $this->moduleAccounts->find($selected, $source);
        }

        return $selected['source'] === $source ? $selected : null;
    }
}
