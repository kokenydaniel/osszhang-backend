<?php

namespace App\Http\Requests\Budget;

use Illuminate\Foundation\Http\FormRequest;

class AddTransactionItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Signed: negative is a withdrawal/refund, but zero is meaningless.
            'amount' => ['required', 'numeric', function (string $attribute, mixed $value, \Closure $fail): void {
                if ((float) $value === 0.0) {
                    $fail('Az összeg nem lehet nulla.');
                }
            }],
            'reason' => 'required|string',
            'date' => 'required|date',
        ];
    }
}
