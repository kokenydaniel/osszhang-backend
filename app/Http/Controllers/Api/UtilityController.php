<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Utility\SettleMonthRequest;
use App\Http\Requests\Utility\StoreUtilityRequest;
use App\Services\UtilityService;
use App\Support\UtilityAgentFields;
use App\Support\UtilitySplit;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UtilityController extends Controller
{
    public function __construct(private readonly UtilityService $utilityService) {}

    public function index(Request $request)
    {
        $household = $request->user()->household()->with('utilitySplitPartner')->first();

        return response()->json($this->utilityService->payloadForHousehold($household->id, $household));
    }

    public function store(StoreUtilityRequest $request)
    {
        try {
            return response()->json(
                $this->utilityService->create($request->user()->household, $request->validated()),
                201,
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function update(Request $request, $id)
    {
        // Generic values, plus legacy ones for older clients; the
        // service normalizes whatever arrives to the generic form.
        $request->validate([
            'splitRule' => ['sometimes', 'nullable', Rule::in(UtilitySplit::acceptedSplitRuleValues())],
            'paidBy' => ['sometimes', 'nullable', Rule::in(UtilitySplit::acceptedPaidByValues())],
            'paidByUserId' => 'sometimes|nullable|integer',
            'partnerSharePercent' => 'sometimes|nullable|numeric|min:0|max:100',
            'splitParticipants' => 'sometimes|nullable|array',
            'splitParticipants.*.userId' => 'sometimes|nullable|integer',
            'splitParticipants.*.user_id' => 'sometimes|nullable|integer',
            'splitParticipants.*.percent' => 'sometimes|nullable|numeric|min:0|max:100',
            'splitParticipants.*.id' => 'sometimes|nullable|string',
            'splitParticipants.*.name' => 'sometimes|nullable|string',
            'splitParticipants.*.memberUserIds' => 'sometimes|nullable|array',
            'splitParticipants.*.memberUserIds.*' => 'integer',
            'splitParticipants.*.member_user_ids' => 'sometimes|nullable|array',
            'splitParticipants.*.member_user_ids.*' => 'integer',
            'privateOwnerUserId' => 'sometimes|nullable|integer',
            'privateOwnerParticipant' => 'sometimes|nullable|array',
            'privateOwnerParticipant.id' => 'sometimes|nullable|string',
            'privateOwnerParticipant.name' => 'sometimes|nullable|string',
            'privateOwnerParticipant.memberUserIds' => 'sometimes|nullable|array',
            'privateOwnerParticipant.memberUserIds.*' => 'integer',
            'privateOwnerParticipant.member_user_ids' => 'sometimes|nullable|array',
            'privateOwnerParticipant.member_user_ids.*' => 'integer',
            ...UtilityAgentFields::billValidationRules(true),
            'type' => 'sometimes|string|max:100',
            'total' => 'sometimes|numeric|min:0',
            'dueDate' => 'sometimes|nullable|date',
            'paidDate' => 'sometimes|nullable|date',
        ]);

        $input = collect(['type', 'total', 'splitRule', 'paidBy', 'paidByUserId', 'partnerSharePercent', 'splitParticipants', 'privateOwnerUserId', 'privateOwnerParticipant', 'dueDate', 'paidDate', 'serviceId', 'meterId', 'documentExtractionId', ...array_keys(UtilityAgentFields::BILL_FIELDS)])
            ->filter(fn ($key) => $request->has($key))
            ->mapWithKeys(fn ($key) => [$key => $request->input($key)])
            ->all();

        try {
            return response()->json(
                $this->utilityService->update($request->user()->household, $id, $input),
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function destroy(Request $request, $id)
    {
        $this->utilityService->delete($request->user()->household_id, $id);

        return response()->json(null, 204);
    }

    public function settleMonth(SettleMonthRequest $request)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json(['message' => 'Csak adminisztrátor rögzíthet elszámolást.'], 403);
        }

        $household = $request->user()->household()->with('utilitySplitPartner')->first();

        try {
            return response()->json(
                $this->utilityService->settleMonth($household, $request->user(), $request->validated()),
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function unsettleMonth(SettleMonthRequest $request)
    {
        if ($request->user()->role !== 'admin') {
            return response()->json(['message' => 'Csak adminisztrátor vonhatja vissza az elszámolást.'], 403);
        }

        try {
            return response()->json(
                $this->utilityService->unsettleMonth($request->user()->household, $request->validated()),
            );
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    public function cloneMonth(Request $request)
    {
        return response()->json(
            $this->utilityService->cloneMonth(
                $request->user()->household,
                (int) $request->month,
                (int) $request->year,
            ),
        );
    }
}
