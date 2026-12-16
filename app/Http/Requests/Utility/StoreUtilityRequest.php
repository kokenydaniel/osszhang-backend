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
            'paidDate' => 'nullable|date',
        ];
    }
}
