<?php

namespace App\Services;

use App\Models\BusinessOrder;
use App\Models\Household;
use App\Support\BusinessSettings;

class BusinessOrderService
{
    public function __construct(
        private readonly EncryptedRecordService $crypto,
    ) {}

    public function listForHousehold(Household $household): array
    {
        return BusinessOrder::where('household_id', $household->id)
            ->orderBy('date', 'desc')
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->get()
            ->map(fn ($o) => $this->crypto->formatBusinessOrder($o, $household))
            ->all();
    }

    public function create(Household $household, array $validated): array
    {
        $biz = $household->resolvedBusinessSettings() ?? BusinessSettings::defaults();

        $defaultStatus = $biz['order_statuses'][0] ?? 'Függőben';
        $orderStatus = trim((string) ($validated['orderStatus'] ?? $validated['order_status'] ?? $defaultStatus));
        if ($orderStatus === '') {
            $orderStatus = $defaultStatus;
        }

        $invoiceId = trim((string) ($validated['invoiceId'] ?? ''));
        $hasInvoice = (bool) ($validated['hasInvoice'] ?? ($invoiceId !== ''));

        $o = new BusinessOrder([
            'household_id' => $household->id,
            'date' => $validated['date'],
            'paid_date' => $validated['paidDate'] ?? null,
            'has_invoice' => $hasInvoice,
            'state' => ($validated['paidDate'] ?? null) ? 'RENDBEN' : 'KINT',
            'order_status' => $orderStatus,
        ]);
        $this->crypto->persistBusinessOrder($o, $household, [
            'customer_name' => $validated['customerName'],
            'amount' => (float) $validated['amount'],
            'channel' => $validated['channel'] ?? ($biz['channels'][0] ?? 'Webshop'),
            'payment_method' => $validated['paymentMethod'] ?? ($biz['payment_methods'][0] ?? 'Kártya'),
            'provider' => $validated['provider'] ?? ($biz['providers'][0] ?? 'Nincs'),
            'destination' => $validated['destination'] ?? ($biz['destinations'][0] ?? 'Szolgáltatónál parkol'),
            'invoice_id' => $invoiceId !== '' ? $invoiceId : null,
        ]);
        $o->save();

        return $this->crypto->formatBusinessOrder($o, $household);
    }

    public function update(Household $household, BusinessOrder $businessOrder, array $validated, array $input): array
    {
        $sensitive = $this->crypto->businessOrderResolved($businessOrder, $household);
        if (array_key_exists('customerName', $validated)) {
            $sensitive['customer_name'] = $validated['customerName'];
        }
        if (array_key_exists('amount', $validated)) {
            $sensitive['amount'] = (float) $validated['amount'];
        }
        if (array_key_exists('channel', $input)) {
            $sensitive['channel'] = $input['channel'];
        }
        if (array_key_exists('paymentMethod', $input)) {
            $sensitive['payment_method'] = $input['paymentMethod'];
        }
        if (array_key_exists('provider', $input)) {
            $sensitive['provider'] = $input['provider'];
        }
        if (array_key_exists('destination', $input)) {
            $sensitive['destination'] = $input['destination'];
        }
        if (array_key_exists('invoiceId', $input)) {
            $sensitive['invoice_id'] = $input['invoiceId'];
        }
        if (array_key_exists('hasInvoice', $input)) {
            $businessOrder->has_invoice = (bool) $input['hasInvoice'];
        } elseif (array_key_exists('invoiceId', $input)) {
            $invoiceTrim = trim((string) ($input['invoiceId'] ?? ''));
            if ($invoiceTrim !== '') {
                $businessOrder->has_invoice = true;
            }
        }
        if (array_key_exists('date', $validated)) {
            $businessOrder->date = $validated['date'];
        }
        // `paidDate: null` is an explicit clear, distinct from omitting the
        // field in a partial update. The null-coalescing operator would
        // incorrectly restore the old date in the first case.
        if (array_key_exists('paidDate', $input)) {
            $businessOrder->paid_date = $input['paidDate'] ?: null;

            if ($businessOrder->paid_date) {
                // A recorded payment date always means the order is paid,
                // even if a stale client sends a contradictory state.
                $businessOrder->state = 'RENDBEN';
            } elseif (array_key_exists('state', $input) && $input['state']) {
                $businessOrder->state = $input['state'];
            } else {
                $businessOrder->state = $businessOrder->state === 'KINT_PARKOL'
                    ? 'KINT_PARKOL'
                    : 'KINT';
            }
        } elseif (array_key_exists('state', $input) && $input['state']) {
            $businessOrder->state = $input['state'];

            // Moving an order back to an unpaid/parked state must not leave
            // behind a payment date that would make it look paid again.
            if ($businessOrder->state !== 'RENDBEN') {
                $businessOrder->paid_date = null;
            }
        }
        if (array_key_exists('orderStatus', $input) || array_key_exists('order_status', $input)) {
            $status = trim((string) ($input['orderStatus'] ?? $input['order_status'] ?? ''));
            if ($status !== '') {
                $businessOrder->order_status = $status;
            }
        }

        $this->crypto->persistBusinessOrder($businessOrder, $household, $sensitive);
        $businessOrder->save();

        return $this->crypto->formatBusinessOrder($businessOrder, $household);
    }

    public function delete(BusinessOrder $businessOrder): void
    {
        $businessOrder->delete();
    }
}
