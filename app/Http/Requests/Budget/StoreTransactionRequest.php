<?php

namespace App\Http\Requests\Budget;

use Illuminate\Foundation\Http\FormRequest;

class StoreTransactionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => 'required|in:income,expense',
            'description' => 'required|string|max:255',
            'category' => 'required|string|max:255',
            'amount' => 'required|numeric|min:0.01',
            'dueDate' => 'required|date',
            'paidDate' => 'nullable|date',
            'isBudget' => 'boolean',
            'isReserve' => 'boolean',
            'walletId' => 'nullable|integer|exists:wallets,id',
            'currency' => 'sometimes|string|max:8',
            'payerUserId' => 'sometimes|nullable|integer',
            'sharingRule' => 'sometimes|nullable|in:equal,income,fixed,own',
        ];
    }
}
