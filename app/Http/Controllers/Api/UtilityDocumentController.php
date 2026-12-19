<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\UtilityAgent\UtilityDocumentService;
use App\Support\HouseholdRole;
use App\Support\UploadContentValidator;
use Illuminate\Http\Request;

/**
 * AI utility-bill document extraction. Routes sit inside the
 * auth:sanctum + household.editor group with premium.ai + throttle:ai;
 * the explicit editor check also covers GET usage and partial members.
 */
class UtilityDocumentController extends Controller
{
    public function __construct(private readonly UtilityDocumentService $documents) {}

    public function usage(Request $request)
    {
        $this->ensureEditor($request);

        return response()->json($this->documents->usage($request->user()->household));
    }

    public function extract(Request $request)
    {
        $this->ensureEditor($request);
        // Content-sniffed validation: image or PDF, size-capped.
        UploadContentValidator::validate(
            $request->file('file'),
            max(1, (int) config('utility_agent.document_max_kb', 8192)),
            ['jpg', 'jpeg', 'png', 'webp', 'pdf'],
            'file',
        );

        return response()->json(
            $this->documents->extract($request->user()->household, $request->user(), $request->file('file'))
        );
    }

    public function attach(Request $request, int $id)
    {
        $this->ensureEditor($request);
        $validated = $request->validate([
            'utilityId' => 'required|integer',
        ]);

        return response()->json(
            $this->documents->attach(
                $request->user()->household,
                $request->user(),
                $id,
                (int) $validated['utilityId'],
            )
        );
    }

    private function ensureEditor(Request $request): void
    {
        $user = $request->user();
        abort_if($user === null || $user->household === null, 403, 'Nincs háztartásod.');
        abort_unless(HouseholdRole::canEdit($user), 403, 'Olvasó jogosultság: a dokumentum-beolvasás nem engedélyezett.');
    }
}
