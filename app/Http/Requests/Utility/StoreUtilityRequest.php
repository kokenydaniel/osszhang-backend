<?php

namespace App\Http\Requests\Utility;

use App\Support\UtilitySplit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreUtilityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => 'required|string|max:100',
            'total' => 'required|numeric|min:0',
            'dueDate' => 'required|date',
            // Generic values, plus the legacy ones for older clients;
            // stored data is always normalized to the generic form.
            'splitRule' => ['nullable', Rule::in(UtilitySplit::acceptedSplitRuleValues())],
            'paidBy' => ['nullable', Rule::in(UtilitySplit::acceptedPaidByValues())],
            // Payer person; same-household membership is checked in
            // UtilityService, which derives the paidBy side from it.
            'paidByUserId' => 'sometimes|nullable|integer',
            // Partner share percent snapshot; absent/null means the
            // household default at creation time.
            'partnerSharePercent' => 'sometimes|nullable|numeric|min:0|max:100',
            // Participant snapshot shape; membership/uniqueness/sum
            // are validated in UtilityService with a clear message.
            'splitParticipants' => 'sometimes|nullable|array',
            'splitParticipants.*.userId' => 'sometimes|nullable|integer',
            'splitParticipants.*.user_id' => 'sometimes|nullable|integer',
            'splitParticipants.*.percent' => 'sometimes|nullable|numeric|min:0|max:100',
            'privateOwnerUserId' => 'sometimes|nullable|integer',
            'paidDate' => 'nullable|date',
        ];
    }
}
