<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuditLogService;
use App\Support\HouseholdRole;
use Illuminate\Http\Request;

/** Household-visible audit log (newest first). */
class AuditLogController extends Controller
{
    public function __construct(private readonly AuditLogService $audit) {}

    public function index(Request $request)
    {
        $user = $request->user();
        // Partial members only see the shared utilities, never the log.
        abort_if($user->role === HouseholdRole::PARTIAL, 403, 'Részleges résztvevőként az audit napló nem elérhető.');
        abort_if($user->household_id === null, 403);

        return response()->json([
            'data' => $this->audit->listForHousehold($user),
        ]);
    }
}
