<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\UtilityAgent\UtilityAgentService;
use App\Support\HouseholdRole;
use Illuminate\Http\Request;

/**
 * Deterministic utility agent overview + decision tasks. The overview
 * is readable by readers; partial members only see their own share.
 * Task decisions are editor-only.
 */
class UtilityAgentController extends Controller
{
    public function __construct(private readonly UtilityAgentService $agent) {}

    public function overview(Request $request)
    {
        $validated = $request->validate([
            'month' => ['sometimes', 'nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
        ]);
        $month = $validated['month'] ?? now('Europe/Budapest')->format('Y-m');

        return response()->json(
            $this->agent->overview($request->user()->household, $request->user(), $month)
        );
    }

    public function approve(Request $request, int $id)
    {
        $this->ensureEditor($request);

        return response()->json(['task' => $this->agent->approve($request->user()->household, $request->user(), $id)]);
    }

    public function dismiss(Request $request, int $id)
    {
        $this->ensureEditor($request);

        return response()->json(['task' => $this->agent->dismiss($request->user()->household, $request->user(), $id)]);
    }

    public function snooze(Request $request, int $id)
    {
        $this->ensureEditor($request);
        $validated = $request->validate([
            'until' => 'required|date|after:today',
        ]);

        return response()->json(['task' => $this->agent->snooze(
            $request->user()->household,
            $request->user(),
            $id,
            $validated['until'],
        )]);
    }

    public function undo(Request $request, int $id)
    {
        $this->ensureEditor($request);

        return response()->json(['task' => $this->agent->undo($request->user()->household, $request->user(), $id)]);
    }

    private function ensureEditor(Request $request): void
    {
        $user = $request->user();
        abort_if($user === null || $user->household === null, 403, 'Nincs háztartásod.');
        abort_unless(HouseholdRole::canEdit($user), 403, 'Olvasó jogosultság: a teendők kezelése nem engedélyezett.');
    }
}
