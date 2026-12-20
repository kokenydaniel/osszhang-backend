<?php

namespace App\Http\Middleware;

use App\Support\HouseholdRole;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureHouseholdEditor
{

    public function handle(Request $request, Closure $next): Response
    {
        $partialUser = $request->user();
        if ($partialUser !== null && $partialUser->role === HouseholdRole::PARTIAL) {
            $allowed = $request->is('api/me', 'api/me/*', 'api/logout', 'api/push-notifications', 'api/push-notifications/*')
                // GET /settlements is allowed: the controller limits a
                // partial member to the utility-split part only. POST
                // stays forbidden.
                || ($request->isMethod('GET') && $request->is('api/household', 'api/utilities', 'api/utilities/*', 'api/settlements'))
                // A partial participant may upload/link a document only
                // to an item they participate in; the controller and
                // document service enforce that narrower scope.
                || ($request->isMethod('POST') && $request->is(
                    'api/utilities/documents/extract',
                    'api/utilities/documents/*/attach',
                    'api/utilities/documents/*/undo-link',
                ));
            if (! $allowed) {
                return response()->json(['message' => 'Részleges résztvevőként csak a közös rezsit láthatod.'], 403);
            }
        }
        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }

        // Personal settings only (own profile / own push devices):
        // reader-role members may manage these without edit rights.
        if ($request->is('api/me', 'api/me/*', 'api/logout', 'api/push-notifications', 'api/push-notifications/*')) {
            return $next($request);
        }

        $user = $request->user();
        if ($user !== null && $user->role === HouseholdRole::PARTIAL
            && $request->isMethod('POST')
            && $request->is(
                'api/utilities/documents/extract',
                'api/utilities/documents/*/attach',
                'api/utilities/documents/*/undo-link',
            )) {
            return $next($request);
        }
        if ($user !== null) {
            HouseholdRole::ensureCanEdit($user);
        }

        return $next($request);
    }
}
