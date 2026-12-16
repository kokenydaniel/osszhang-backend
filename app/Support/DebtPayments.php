<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Shared shape and rules for the common debt-payment record stored in the
 * encrypted `installment_payments` list of a debt. Both the budget page
 * (source=budget) and the debts page (source=debt_pay) write the same
 * record; `kind` says whether it is the month's regular instalment or an
 * extra (pre)payment on top of it.
 *
 * Stored row (snake_case, inside the encrypted payload):
 *   id, kind, kind_explicit, period, paid_at, amount, source, note,
 *   principal_amount, interest_amount, fee_amount
 *
 * Legacy rows (written before `kind` existed) carry no id/kind/breakdown:
 *  - source=budget   -> kind=installment (it was the monthly instalment)
 *  - source=debt_pay -> kind=extra with kind_explicit=false, i.e. unknown:
 *    it may in fact have been that month's instalment recorded from the
 *    debts page, so it still blocks a second instalment for the period
 *    until the user explicitly classifies it. Existing duplicates are
 *    only flagged this way, never deleted automatically.
 *  - breakdown defaults to principal=amount, interest=fee=0, because the
 *    legacy flow added the full amount to paidAmount.
 *
 * Legacy ids are derived deterministically from the debt id, the row
 * position and its content, so a row keeps the same id across reads even
 * before the normalised form is persisted by the next mutation.
 */
final class DebtPayments
{
    public const KIND_INSTALLMENT = 'installment';

    public const KIND_EXTRA = 'extra';

    public const KINDS = [self::KIND_INSTALLMENT, self::KIND_EXTRA];

    public const SOURCES = ['budget', 'debt_pay'];

    /** Status labels shared with the frontend's deriveStatus(). */
    public static function deriveStatus(float $paidAmount, float $targetAmount): string
    {
        return $paidAmount >= $targetAmount ? 'Maradt' : 'Van még';
    }

    public static function isValidPeriod(mixed $period): bool
    {
        return is_string($period) && preg_match('/^\d{4}-\d{2}$/', $period) === 1;
    }

    /**
     * Normalise raw stored rows into the stored shape above.
     * Rows that cannot be understood (not an array, invalid period) are
     * dropped here; callers that persist the result and want to preserve
     * such rows verbatim should use splitValidRows() instead.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function normalizeRows(array $raw, int|string|null $debtId = null): array
    {
        return self::splitValidRows($raw, $debtId)['valid'];
    }

    /**
     * @return array{valid: array<int, array<string, mixed>>, invalid: array<int, mixed>}
     */
    public static function splitValidRows(array $raw, int|string|null $debtId = null): array
    {
        $valid = [];
        $invalid = [];
        $seenIds = [];

        foreach (array_values($raw) as $index => $row) {
            if (! is_array($row) || ! self::isValidPeriod($row['period'] ?? null)) {
                $invalid[] = $row;

                continue;
            }

            $normalized = self::normalizeRow($row, $debtId, $index);
            if (isset($seenIds[$normalized['id']])) {
                $normalized['id'] = self::legacyId($debtId, $index, $normalized, $index + 1);
            }
            $seenIds[$normalized['id']] = true;
            $valid[] = $normalized;
        }

        return ['valid' => $valid, 'invalid' => $invalid];
    }

    /**
     * @param  array<string, mixed>  $row  stored (snake_case) or API (camelCase) row
     * @return array<string, mixed> stored-shape row
     */
    public static function normalizeRow(array $row, int|string|null $debtId = null, int $index = 0): array
    {
        $source = $row['source'] ?? null;
        $source = in_array($source, self::SOURCES, true) ? $source : 'budget';

        $kind = $row['kind'] ?? null;
        if (in_array($kind, self::KINDS, true)) {
            $kindExplicit = array_key_exists('kind_explicit', $row)
                ? (bool) $row['kind_explicit']
                : (array_key_exists('kindExplicit', $row) ? (bool) $row['kindExplicit'] : true);
        } else {
            $kind = $source === 'debt_pay' ? self::KIND_EXTRA : self::KIND_INSTALLMENT;
            $kindExplicit = false;
        }

        $amount = round((float) ($row['amount'] ?? 0), 2);
        $paidAt = $row['paid_at'] ?? $row['paidAt'] ?? null;
        $note = $row['note'] ?? null;

        $principal = $row['principal_amount'] ?? $row['principalAmount'] ?? null;
        $interest = $row['interest_amount'] ?? $row['interestAmount'] ?? null;
        $fee = $row['fee_amount'] ?? $row['feeAmount'] ?? null;
        if ($principal === null && $interest === null && $fee === null) {
            // Legacy row: the full amount counted towards paidAmount.
            $principal = $amount;
            $interest = 0.0;
            $fee = 0.0;
        } else {
            $interest = round(max(0.0, (float) ($interest ?? 0)), 2);
            $fee = round(max(0.0, (float) ($fee ?? 0)), 2);
            $principal = $principal === null
                ? round(max(0.0, $amount - $interest - $fee), 2)
                : round(max(0.0, (float) $principal), 2);
        }

        $normalized = [
            'id' => null,
            'kind' => $kind,
            'kind_explicit' => $kindExplicit,
            'period' => (string) $row['period'],
            'paid_at' => is_string($paidAt) && $paidAt !== '' ? $paidAt : null,
            'amount' => $amount,
            'source' => $source,
            'note' => is_string($note) && trim($note) !== '' ? trim($note) : null,
            'principal_amount' => round((float) $principal, 2),
            'interest_amount' => round((float) $interest, 2),
            'fee_amount' => round((float) $fee, 2),
        ];

        $id = $row['id'] ?? null;
        $normalized['id'] = is_string($id) && Str::isUuid($id)
            ? $id
            : self::legacyId($debtId, $index, $normalized);

        return $normalized;
    }

    /**
     * Deterministic UUID for a legacy row without a stored id, stable
     * across reads as long as the row content and position are unchanged.
     *
     * @param  array<string, mixed>  $normalizedRow
     */
    public static function legacyId(int|string|null $debtId, int $index, array $normalizedRow, int $salt = 0): string
    {
        $seed = implode('|', [
            (string) ($debtId ?? ''),
            (string) $index,
            (string) ($normalizedRow['period'] ?? ''),
            (string) ($normalizedRow['paid_at'] ?? ''),
            number_format((float) ($normalizedRow['amount'] ?? 0), 2, '.', ''),
            (string) ($normalizedRow['source'] ?? ''),
            (string) ($normalizedRow['note'] ?? ''),
            (string) $salt,
        ]);
        $hash = hash('sha256', 'debt-payment:'.$seed);

        // Shape the hash as a version-5-style UUID.
        return sprintf(
            '%s-%s-5%s-%s%s-%s',
            substr($hash, 0, 8),
            substr($hash, 8, 4),
            substr($hash, 13, 3),
            dechex(8 + (hexdec($hash[16]) & 3)),
            substr($hash, 17, 3),
            substr($hash, 20, 12),
        );
    }

    /**
     * Whether the row occupies the period's regular-instalment slot:
     * an instalment, or a legacy row whose kind was never explicitly
     * classified (it may have been the instalment). An explicitly
     * classified extra payment never blocks.
     *
     * @param  array<string, mixed>  $row  stored-shape row
     */
    public static function blocksInstallment(array $row): bool
    {
        return ($row['kind'] ?? null) === self::KIND_INSTALLMENT
            || empty($row['kind_explicit']);
    }

    /**
     * Months that count as "instalment paid": periods with an instalment
     * (or an unclassified legacy row, preserving the old behaviour).
     * Explicit extra payments do not mark the month paid.
     *
     * @param  array<int, array<string, mixed>>  $rows  stored-shape rows
     * @return array<int, string>
     */
    public static function derivePaidMonths(array $rows): array
    {
        $months = [];
        foreach ($rows as $row) {
            if (self::blocksInstallment($row)) {
                $months[(string) $row['period']] = true;
            }
        }
        $months = array_keys($months);
        sort($months);

        return $months;
    }

    /**
     * Default principal/interest/fee split when the caller did not supply
     * a breakdown. Extra payments are all principal; for a regular
     * instalment the interest part is estimated from the remaining
     * balance before this payment.
     *
     * @return array{principal_amount: float, interest_amount: float, fee_amount: float}
     */
    public static function defaultBreakdown(
        string $kind,
        float $amount,
        float $remainingBefore,
        ?float $annualInterestRate,
    ): array {
        $amount = round($amount, 2);
        if ($kind === self::KIND_EXTRA) {
            return ['principal_amount' => $amount, 'interest_amount' => 0.0, 'fee_amount' => 0.0];
        }

        $rate = max(0.0, (float) ($annualInterestRate ?? 0));
        $interest = round(min($amount, max(0.0, $remainingBefore) * $rate / 1200), 2);

        return [
            'principal_amount' => round($amount - $interest, 2),
            'interest_amount' => $interest,
            'fee_amount' => 0.0,
        ];
    }

    /**
     * API (camelCase) representation of a stored-shape row.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function formatRow(array $row): array
    {
        return [
            'id' => $row['id'],
            'kind' => $row['kind'],
            'kindExplicit' => (bool) ($row['kind_explicit'] ?? false),
            'period' => $row['period'],
            'paidAt' => $row['paid_at'] ?? null,
            'amount' => (float) $row['amount'],
            'source' => $row['source'],
            'note' => $row['note'] ?? null,
            'principalAmount' => (float) $row['principal_amount'],
            'interestAmount' => (float) $row['interest_amount'],
            'feeAmount' => (float) $row['fee_amount'],
        ];
    }
}
