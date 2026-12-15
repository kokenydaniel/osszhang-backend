<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\WaitlistService;
use Illuminate\Http\Request;

/** Platform-admin only (route group enforces platform.admin). */
class AdminWaitlistController extends Controller
{
    public function __construct(private readonly WaitlistService $waitlist) {}

    public function index(Request $request)
    {
        return response()->json([
            'data' => $this->waitlist->list($request->query('status')),
        ]);
    }

    public function approve(Request $request, int $id)
    {
        return response()->json([
            'data' => $this->waitlist->approve($request->user(), $id),
        ]);
    }

    public function reject(Request $request, int $id)
    {
        return response()->json([
            'data' => $this->waitlist->reject($request->user(), $id),
        ]);
    }
}
