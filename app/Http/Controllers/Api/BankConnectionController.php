<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Bank\BankSyncService;
use App\Services\Bank\EnableBankingException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Bank balance sync endpoints. All routes sit behind auth:sanctum +
 * household.editor; every service call is scoped to the caller's
 * household. Errors are structured {message, code, error_code} and
 * never carry amounts or bank identifiers.
 */
class BankConnectionController extends Controller
{
    public function __construct(private readonly BankSyncService $bank) {}

    public function status(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->bank->status($request->user())]);
    }

    public function aspsps(): JsonResponse
    {
        try {
            return response()->json(['data' => $this->bank->aspsps()]);
        } catch (EnableBankingException $e) {
            return $this->error($e);
        }
    }

    public function auth(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'aspsp_name' => ['required', 'string', 'max:255'],
            'aspsp_country' => ['sometimes', 'string', 'size:2'],
            'wallet_id' => ['sometimes', 'nullable', 'integer'],
        ]);

        try {
            $result = $this->bank->startAuth(
                $request->user(),
                $validated['aspsp_name'],
                $validated['aspsp_country'] ?? 'HU',
                isset($validated['wallet_id']) ? (int) $validated['wallet_id'] : null,
            );
        } catch (EnableBankingException $e) {
            return $this->error($e);
        }

        return response()->json(['data' => $result]);
    }

    public function callback(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:4096'],
            'state' => ['required', 'string', 'max:255'],
        ]);

        try {
            $result = $this->bank->handleCallback(
                $request->user(),
                $validated['code'],
                $validated['state'],
            );
        } catch (EnableBankingException $e) {
            return $this->error($e);
        }

        return response()->json(['data' => $result]);
    }

    public function sync(Request $request): JsonResponse
    {
        try {
            $result = $this->bank->sync($request->user());
        } catch (EnableBankingException $e) {
            return $this->error($e);
        }

        return response()->json(['data' => $result]);
    }

    public function manualOverride(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        try {
            $result = $this->bank->setManualOverride(
                $request->user(),
                (bool) $validated['enabled'],
            );
        } catch (EnableBankingException $e) {
            return $this->error($e);
        }

        return response()->json(['data' => $result]);
    }

    public function destroy(Request $request): JsonResponse
    {
        try {
            $result = $this->bank->disconnect($request->user());
        } catch (EnableBankingException $e) {
            return $this->error($e);
        }

        return response()->json(['data' => $result]);
    }

    private function error(EnableBankingException $e): JsonResponse
    {
        return response()->json([
            'message' => $e->getMessage(),
            'code' => $e->errorCode,
            'error_code' => $e->errorCode,
        ], $e->httpStatus);
    }
}
