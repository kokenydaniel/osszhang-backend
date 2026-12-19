<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\UtilityAgent\UtilityServiceManager;
use App\Support\HouseholdRole;
use App\Support\UtilityAgentFields;
use Illuminate\Http\Request;

/**
 * Utility services/contracts CRUD. Readers and partial members may
 * list (partial members only see services linked to their shared
 * bills, without contract money details); mutations are editor-only.
 */
class UtilityServiceController extends Controller
{
    public function __construct(private readonly UtilityServiceManager $services) {}

    public function index(Request $request)
    {
        return response()->json([
            'services' => $this->services->listForHousehold(
                $request->user()->household,
                $request->user(),
            ),
        ]);
    }

    public function store(Request $request)
    {
        $this->ensureEditor($request);
        $validated = $request->validate(UtilityAgentFields::serviceValidationRules(true));

        try {
            return response()->json(
                $this->services->create($request->user()->household, $validated),
                201,
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function update(Request $request, int $id)
    {
        $this->ensureEditor($request);
        $validated = $request->validate(UtilityAgentFields::serviceValidationRules(false));

        try {
            return response()->json(
                $this->services->update($request->user()->household, $id, $validated),
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function destroy(Request $request, int $id)
    {
        $this->ensureEditor($request);
        $this->services->delete($request->user()->household, $id);

        return response()->json(null, 204);
    }

    private function ensureEditor(Request $request): void
    {
        $user = $request->user();
        abort_if($user === null || $user->household === null, 403, 'Nincs háztartásod.');
        abort_unless(HouseholdRole::canEdit($user), 403, 'Olvasó jogosultság: a szolgáltatások módosítása nem engedélyezett.');
    }
}
