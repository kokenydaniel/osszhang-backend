<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AiReceiptService;
use App\Support\HouseholdRole;
use App\Support\UploadContentValidator;
use Illuminate\Http\Request;

/**
 * AI receipt extraction endpoints. Routes sit inside the
 * auth:sanctum + household.editor group with premium.ai + throttle:ai;
 * the explicit editor check here also covers the GET usage endpoint
 * (household.editor lets readers through on GET) and partial members.
 */
class AiReceiptController extends Controller
{
    public function __construct(private readonly AiReceiptService $receipts) {}

    public function usage(Request $request)
    {
        $this->ensureEditor($request);

        return response()->json($this->receipts->usage($request->user()->household));
    }

    public function extract(Request $request)
    {
        $this->ensureEditor($request);
        // Content-sniffed validation: jpeg/png/webp only, max ~8MB.
        UploadContentValidator::validate($request->file('image'), 8192, ['jpg', 'jpeg', 'png', 'webp'], 'image');

        return response()->json(
            $this->receipts->extract($request->user()->household, $request->user(), $request->file('image'))
        );
    }

    public function attach(Request $request, int $id)
    {
        $this->ensureEditor($request);
        $validated = $request->validate([
            'transactionId' => 'nullable|integer',
            'ledgerEntryId' => 'nullable|integer',
        ]);
        $transactionId = isset($validated['transactionId']) ? (int) $validated['transactionId'] : null;
        $ledgerEntryId = isset($validated['ledgerEntryId']) ? (int) $validated['ledgerEntryId'] : null;
        abort_if(($transactionId === null) === ($ledgerEntryId === null), 422, 'Pontosan egy tételt adj meg: transactionId vagy ledgerEntryId.');

        return response()->json(
            $this->receipts->attach($request->user()->household, $request->user(), $id, $transactionId, $ledgerEntryId)
        );
    }

    private function ensureEditor(Request $request): void
    {
        $user = $request->user();
        abort_if($user === null || $user->household === null, 403, 'Nincs háztartásod.');
        abort_unless(HouseholdRole::canEdit($user), 403, 'Olvasó jogosultság: az AI nyugta beolvasása nem engedélyezett.');
    }
}
