<?php

namespace App\Http\Middleware;

use App\Support\AccessControl;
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
                || ($request->isMethod('GET') && $request->is('api/household', 'api/utilities', 'api/utilities/*'));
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

        if ($request->is('api/tools/travel/plan', 'api/tools/travel/pdf') && $request->isMethod('POST')) {
            $user = $request->user();
            if ($user !== null && AccessControl::canAccessModule($user, 'travel_planner')) {
                return $next($request);
            }
        }

        $user = $request->user();
        if ($user !== null) {
            HouseholdRole::ensureCanEdit($user);
        }

        return $next($request);
    }
}
