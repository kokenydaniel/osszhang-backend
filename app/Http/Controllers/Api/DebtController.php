<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DebtService;
use Illuminate\Http\Request;

class DebtController extends Controller
{
    public function __construct(private readonly DebtService $debtService) {}

    public function index(Request $request)
    {
        $walletId = $request->filled('walletId') ? (int) $request->query('walletId') : null;

        return response()->json(
            $this->debtService->listForUser($request->user(), $walletId),
        );
    }

    public function store(Request $request)
    {
        $v = $request->validate([
            'name' => 'required|string|max:255',
            'targetAmount' => 'required|numeric|min:0.01',
            'paidAmount' => 'nullable|numeric|min:0',
            'annualInterestRate' => 'nullable|numeric|min:0|max:100',
            'minimumPayment' => 'nullable|numeric|min:0',
            'dueDay' => 'nullable|integer|min:1|max:31',
            'status' => 'nullable|string',
            'walletId' => 'sometimes|integer|exists:wallets,id',
            ...$this->budgetSyncRules(),
        ]);

        return response()->json(
            $this->debtService->create($request->user(), $v),
            201,
        );
    }

    public function update(Request $request, $id)
    {
        $v = $request->validate([
            'name' => 'sometimes|string|max:255',
            'targetAmount' => 'sometimes|numeric|min:0.01',
            'paidAmount' => 'sometimes|numeric|min:0',
            'annualInterestRate' => 'nullable|numeric|min:0|max:100',
            'minimumPayment' => 'nullable|numeric|min:0',
            'dueDay' => 'nullable|integer|min:1|max:31',
            'status' => 'sometimes|string',
            ...$this->budgetSyncRules(),
        ]);

        return response()->json(
            $this->debtService->update($request->user(), $id, $v),
        );
    }

    public function destroy(Request $request, $id)
    {
        $this->debtService->delete($request->user(), $id);

        return response()->json(null, 204);
    }

    /**
     * Dedicated payment endpoints: one common record for instalments
     * recorded from the budget page and extra payments from the debts
     * page. All three return the formatted debt.
     */
    public function storePayment(Request $request, $id)
    {
        $v = $request->validate([
            'period' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'paidAt' => 'nullable|date_format:Y-m-d',
            'amount' => 'required|numeric|min:0.01',
            'source' => 'sometimes|nullable|string|in:budget,debt_pay',
            'kind' => 'sometimes|nullable|string|in:installment,extra',
            'note' => 'nullable|string|max:500',
            ...$this->breakdownRules(),
        ]);

        return response()->json(
            $this->debtService->createPayment($request->user(), $id, $v),
            201,
        );
    }

    public function updatePayment(Request $request, $id, $paymentId)
    {
        $v = $request->validate([
            'period' => ['sometimes', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'paidAt' => 'nullable|date_format:Y-m-d',
            'amount' => 'sometimes|numeric|min:0.01',
            'source' => 'sometimes|nullable|string|in:budget,debt_pay',
            'kind' => 'sometimes|nullable|string|in:installment,extra',
            'note' => 'nullable|string|max:500',
            ...$this->breakdownRules(),
        ]);

        return response()->json(
            $this->debtService->updatePayment($request->user(), $id, $paymentId, $v),
        );
    }

    public function destroyPayment(Request $request, $id, $paymentId)
    {
        return response()->json(
            $this->debtService->deletePayment($request->user(), $id, $paymentId),
        );
    }

    public function dismissDuplicateWarning(Request $request, $id)
    {
        $v = $request->validate([
            'key' => ['required', 'string', 'max:255', 'regex:/^(budget-transaction|installment-period):[A-Za-z0-9:_\-]+$/'],
        ]);

        return response()->json(
            $this->debtService->dismissDuplicateWarning($request->user(), $id, $v['key']),
        );
    }

    private function budgetSyncRules(): array
    {
        return [
            'budgetSyncEnabled' => 'sometimes|boolean',
            'budgetStartYear' => 'nullable|integer|min:2000|max:2100',
            'budgetStartMonth' => 'nullable|integer|min:1|max:12',
            'paidInstallmentMonths' => 'sometimes|array',
            'paidInstallmentMonths.*' => 'string|regex:/^\d{4}-\d{2}$/',
            'installmentPayments' => 'sometimes|array',
            'installmentPayments.*.id' => 'sometimes|nullable|uuid',
            'installmentPayments.*.kind' => 'sometimes|nullable|string|in:installment,extra',
            'installmentPayments.*.kindExplicit' => 'sometimes|boolean',
            'installmentPayments.*.period' => 'required_with:installmentPayments|string|regex:/^\d{4}-\d{2}$/',
            'installmentPayments.*.paidAt' => 'nullable|date_format:Y-m-d',
            'installmentPayments.*.amount' => 'required_with:installmentPayments|numeric|min:0.01',
            'installmentPayments.*.source' => 'required_with:installmentPayments|string|in:budget,debt_pay',
            'installmentPayments.*.note' => 'nullable|string|max:500',
            'installmentPayments.*.principalAmount' => 'sometimes|nullable|numeric|min:0',
            'installmentPayments.*.interestAmount' => 'sometimes|nullable|numeric|min:0',
            'installmentPayments.*.feeAmount' => 'sometimes|nullable|numeric|min:0',
        ];
    }

    private function breakdownRules(): array
    {
        return [
            'principalAmount' => 'sometimes|nullable|numeric|min:0',
            'interestAmount' => 'sometimes|nullable|numeric|min:0',
            'feeAmount' => 'sometimes|nullable|numeric|min:0',
        ];
    }
}
