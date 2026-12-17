<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuditLogService;
use App\Services\SharingService;
use App\Support\HouseholdRole;
use Illuminate\Http\Request;

class SharingController extends Controller
{
    public function __construct(
        private readonly SharingService $sharing,
        private readonly AuditLogService $audit,
    ) {}

    public function showSharing(Request $request)
    {
        $settings = $this->sharing->resolve($request->user()->household);

        // Settings at top level and nested, so either client shape works.
        return response()->json(array_merge($settings, ['sharing' => $settings]));
    }

    public function updateSharing(Request $request)
    {
        $request->validate([
            'mode' => 'sometimes|string|max:32',
            'sharing' => 'sometimes|array',
            'sharing.mode' => 'sometimes|string|max:32',
            'category_rules' => 'sometimes|array',
            'categoryRules' => 'sometimes|array',
            'member_incomes' => 'sometimes|array',
            'memberIncomes' => 'sometimes|array',
            'fixed_contributions' => 'sometimes|array',
            'fixedContributions' => 'sometimes|array',
        ]);

        $settings = $this->sharing->updateSettings($request->user()->household, $request->all());

        // Mode only — member incomes/contributions are amounts and
        // never belong in the audit log.
        $this->audit->record(
            'sharing.changed',
            $request->user()->id,
            $request->user()->household_id,
            'household',
            $request->user()->household_id,
            ['mode' => $settings['mode'] ?? null],
        );

        return response()->json(array_merge($settings, ['sharing' => $settings]));
    }

    public function settlements(Request $request)
    {
        $user = $request->user();
        $household = $user->household;

        if ($user->role === HouseholdRole::PARTIAL) {
            // A partial member only sees the utility-split part — never
            // the household's sharing balances or settlement history.
            return response()->json([
                'balances' => [],
                'history' => [],
                'sharing' => SharingService::defaults(),
                'utility_split' => $this->sharing->utilitySplitPayload($household, $user),
            ]);
        }

        return response()->json(
            $this->sharing->settlementsPayload($household, $request->user()),
        );
    }

    public function storeSettlement(Request $request)
    {
        $request->validate([
            'fromUserId' => 'sometimes|integer',
            'from_user_id' => 'sometimes|integer',
            'toUserId' => 'sometimes|integer',
            'to_user_id' => 'sometimes|integer',
            'amount' => 'required|numeric|min:0.01',
            'note' => 'sometimes|nullable|string|max:255',
        ]);

        $household = $request->user()->household;
        $settlement = $this->sharing->recordSettlement($household, $request->user(), $request->all());

        return response()->json(array_merge(
            $this->sharing->settlementsPayload($household, $request->user()),
            ['settlement' => [
                'id' => $settlement->id,
                'from_user_id' => (int) $settlement->from_user_id,
                'to_user_id' => (int) $settlement->to_user_id,
                'amount' => (float) $settlement->amount,
                'note' => $settlement->note,
                'created_by' => $settlement->created_by !== null ? (int) $settlement->created_by : null,
                'created_at' => $settlement->created_at?->toIso8601String(),
            ]],
        ), 201);
    }
}
