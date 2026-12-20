<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\UtilityAgent\UtilityDocumentService;
use App\Support\HouseholdRole;
use App\Support\UploadContentValidator;
use Illuminate\Http\Request;

/**
 * AI utility-bill document extraction. Editors may link any visible
 * household item; a partial participant only their own upload to an
 * item they participate in. Readers/viewers cannot modify.
 */
class UtilityDocumentController extends Controller
{
    public function __construct(private readonly UtilityDocumentService $documents) {}

    public function usage(Request $request)
    {
        $this->ensureCanUseDocuments($request);

        return response()->json($this->documents->usage($request->user()->household));
    }

    public function extract(Request $request)
    {
        $this->ensureCanUseDocuments($request);
        // Content-sniffed validation: image or PDF, size-capped.
        UploadContentValidator::validate(
            $request->file('file'),
            max(1, (int) config('utility_agent.document_max_kb', 8192)),
            ['jpg', 'jpeg', 'png', 'webp', 'pdf'],
            'file',
        );

        $context = $request->validate([
            'serviceId' => 'sometimes|nullable|integer',
            'meterId' => 'sometimes|nullable|integer',
        ]);

        return response()->json(
            $this->documents->extract(
                $request->user()->household,
                $request->user(),
                $request->file('file'),
                $context,
            )
        );
    }

    public function attach(Request $request, int $id)
    {
        $this->ensureCanUseDocuments($request);
        $validated = $request->validate([
            'utilityId' => 'required|integer',
            'serviceId' => 'sometimes|nullable|integer',
            'meterId' => 'sometimes|nullable|integer',
            'fields' => 'sometimes|nullable|array',
            'fields.*' => 'nullable',
        ]);

        return response()->json(
            $this->documents->attach(
                $request->user()->household,
                $request->user(),
                $id,
                (int) $validated['utilityId'],
                $validated,
            )
        );
    }

    public function undoLink(Request $request, int $id)
    {
        $this->ensureCanUseDocuments($request);

        return response()->json(
            $this->documents->undoLink($request->user()->household, $request->user(), $id)
        );
    }

    private function ensureCanUseDocuments(Request $request): void
    {
        $user = $request->user();
        abort_if($user === null || $user->household === null, 403, 'Nincs háztartásod.');
        abort_unless(
            HouseholdRole::canEdit($user) || $user->role === HouseholdRole::PARTIAL,
            403,
            'Olvasó jogosultság: a dokumentum-beolvasás nem engedélyezett.',
        );
    }
}
