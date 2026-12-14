<?php

namespace App\Http\Requests\BusinessOrder;

use Illuminate\Foundation\Http\FormRequest;

class StoreBusinessOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'customerName' => 'required',
            'amount' => 'required|numeric|min:0.01',
            'date' => 'required|date',
            'channel' => 'nullable|string',
            'paymentMethod' => 'nullable|string',
            'provider' => 'nullable|string',
            'destination' => 'nullable|string',
            'paidDate' => 'nullable|date',
            'invoiceId' => 'nullable|string',
            'hasInvoice' => 'sometimes|boolean',
            'orderStatus' => 'nullable|string|max:100',
            'order_status' => 'nullable|string|max:100',
        ];
    }
}
