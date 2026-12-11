<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ConfirmFormDraftSave
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $draftId = $request->input('_pms_draft_id');

        // PMS mutations flash status only after saving. Authentication redirects,
        // validation failures and cancelled confirmations must retain the draft.
        $newFlash = $request->session()->get('_flash.new', []);
        $savedResponse = $response->isRedirect()
            || ($response instanceof JsonResponse && $response->isSuccessful() && ($response->getData(true)['success'] ?? false) === true);
        if (! $request->isMethodSafe()
            && $request->user()
            && is_string($draftId)
            && preg_match('/\A[a-zA-Z0-9-]{16,80}\z/', $draftId)
            && $savedResponse
            && in_array('status', $newFlash, true)
            && ! in_array('errors', $newFlash, true)) {
            $completed = $request->session()->get('pms_completed_drafts', []);
            $completed[] = $draftId;
            $request->session()->put('pms_completed_drafts', array_slice(array_values(array_unique($completed)), -100));
        }

        return $response;
    }
}
