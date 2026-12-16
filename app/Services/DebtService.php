<?php

namespace App\Services;

use App\Models\Attachment;
use App\Models\Debt;
use App\Models\Household;
use App\Models\User;
use App\Models\Wallet;
use App\Support\DebtPayments;
use App\Support\HouseholdRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DebtService
{
    public function __construct(
        private readonly EncryptedRecordService $crypto,
        private readonly WalletProvisioningService $wallets,
        private readonly AttachmentService $attachments,
    ) {}

    public function listForUser(User $user, ?int $walletId = null): array
    {
        $household = $this->requireHousehold($user);

        return $this->accessibleDebtsQuery($user, $walletId)
            ->withCount('attachments')
            ->get()
            ->map(fn ($d) => $this->crypto->formatDebt($d, $household))
            ->all();
    }

    public function create(User $user, array $validated): array
    {
        $household = $this->requireHousehold($user);
        $wallet = $this->resolveWalletForMutation(
            $user,
            isset($validated['walletId']) ? (int) $validated['walletId'] : null,
        );

        $d = new Debt([
            'household_id' => $household->id,
            'wallet_id' => $wallet->id,
        ]);
        $this->crypto->persistDebt($d, $household, $this->sensitiveFromValidated($validated, [
            'name' => $validated['name'],
            'target_amount' => (float) $validated['targetAmount'],
            'paid_amount' => (float) ($validated['paidAmount'] ?? 0),
            'annual_interest_rate' => $validated['annualInterestRate'] ?? null,
            'minimum_payment' => $validated['minimumPayment'] ?? null,
            'due_day' => $validated['dueDay'] ?? null,
            'status' => $validated['status'] ?? 'Még fizetendő',
        ]));
        $d->save();

        return $this->crypto->formatDebt($d, $household);
    }

    public function update(User $user, int|string $id, array $validated): array
    {
        $household = $this->requireHousehold($user);

        return DB::transaction(function () use ($user, $household, $id, $validated) {
            $d = $this->findAccessibleDebtForUpdate($user, $id);

            $sensitive = $this->crypto->debtResolved($d, $household);
            if (array_key_exists('name', $validated)) {
                $sensitive['name'] = $validated['name'];
            }
            if (array_key_exists('targetAmount', $validated)) {
                $sensitive['target_amount'] = (float) $validated['targetAmount'];
            }
            if (array_key_exists('paidAmount', $validated)) {
                $sensitive['paid_amount'] = (float) $validated['paidAmount'];
            }
            if (array_key_exists('annualInterestRate', $validated)) {
                $sensitive['annual_interest_rate'] = $validated['annualInterestRate'];
            }
            if (array_key_exists('minimumPayment', $validated)) {
                $sensitive['minimum_payment'] = $validated['minimumPayment'];
            }
            if (array_key_exists('dueDay', $validated)) {
                $sensitive['due_day'] = $validated['dueDay'];
            }
            if (array_key_exists('status', $validated)) {
                $sensitive['status'] = $validated['status'];
            }
            $sensitive = $this->mergeBudgetFields($sensitive, $validated, $d->id);

            $this->crypto->persistDebt($d, $household, $sensitive);
            $d->save();

            return $this->crypto->formatDebt($d, $household);
        });
    }

    public function delete(User $user, int|string $id): void
    {
        $debt = $this->findAccessibleDebt($user, $id);

        $stored = Attachment::query()
            ->where('attachable_type', $debt->getMorphClass())
            ->where('attachable_id', $debt->id)
            ->get();

        foreach ($stored as $attachment) {
            $this->attachments->delete($attachment);
        }

        $debt->delete();
    }

    /**
     * Record one payment (regular instalment or extra) on a debt. This is
     * the common write path for both the budget page and the debts page:
     * the same record lands in installment_payments either way, so the
     * same month's instalment cannot be recorded twice.
     */
    public function createPayment(User $user, int|string $id, array $validated): array
    {
        return $this->mutatePayments($user, $id, function (array $sensitive, array $rows) use ($validated) {
            // Without an explicit kind the payment counts as the month's
            // regular instalment, so duplicate protection always applies;
            // an extra payment must say so explicitly.
            $kind = $validated['kind'] ?? DebtPayments::KIND_INSTALLMENT;
            $period = (string) $validated['period'];
            $amount = round((float) $validated['amount'], 2);

            if ($kind === DebtPayments::KIND_INSTALLMENT) {
                $existing = $this->blockingPaymentForPeriod($rows, $period);
                if ($existing !== null) {
                    $this->throwDuplicateInstallment($period, $existing);
                }
            }

            $breakdown = $this->resolveBreakdown(
                $validated,
                $kind,
                $amount,
                $this->remainingBefore($sensitive),
                $this->annualRate($sensitive),
            );

            $rows[] = [
                'id' => (string) Str::uuid(),
                'kind' => $kind,
                'kind_explicit' => true,
                'period' => $period,
                'paid_at' => $validated['paidAt'] ?? null,
                'amount' => $amount,
                'source' => $validated['source']
                    ?? ($kind === DebtPayments::KIND_EXTRA ? 'debt_pay' : 'budget'),
                'note' => $this->cleanNote($validated['note'] ?? null),
                ...$breakdown,
            ];

            $sensitive['paid_amount'] = $this->adjustPaidAmount(
                $sensitive,
                $breakdown['principal_amount'],
            );

            return [$sensitive, $rows];
        });
    }

    public function updatePayment(User $user, int|string $id, string $paymentId, array $validated): array
    {
        return $this->mutatePayments($user, $id, function (array $sensitive, array $rows) use ($paymentId, $validated) {
            $index = $this->findPaymentIndex($rows, $paymentId);
            $old = $rows[$index];

            $kind = $validated['kind'] ?? $old['kind'];
            $kindExplicit = isset($validated['kind'])
                ? true
                : (bool) $old['kind_explicit'];
            $period = array_key_exists('period', $validated) ? (string) $validated['period'] : $old['period'];
            $amount = array_key_exists('amount', $validated)
                ? round((float) $validated['amount'], 2)
                : (float) $old['amount'];

            if ($kind === DebtPayments::KIND_INSTALLMENT) {
                $others = array_values(array_filter(
                    $rows,
                    fn (array $row, int $i) => $i !== $index
                        && $row['period'] === $period
                        && DebtPayments::blocksInstallment($row),
                    ARRAY_FILTER_USE_BOTH,
                ));
                // Editing a row that already occupied this period's
                // instalment slot (including a pre-existing legacy
                // duplicate) is allowed; moving/classifying a payment
                // into an occupied slot is not.
                $alreadyOccupiedSlot = $old['period'] === $period
                    && DebtPayments::blocksInstallment($old);
                if ($others !== [] && ! $alreadyOccupiedSlot) {
                    $this->throwDuplicateInstallment($period, $others[0]);
                }
            }

            $remainingExcludingSelf = (float) ($sensitive['target_amount'] ?? 0)
                - ((float) ($sensitive['paid_amount'] ?? 0) - (float) $old['principal_amount']);
            if ($this->hasBreakdownInput($validated)) {
                $breakdown = $this->resolveBreakdown(
                    $validated,
                    $kind,
                    $amount,
                    $remainingExcludingSelf,
                    $this->annualRate($sensitive),
                    $old,
                );
            } elseif ($amount !== (float) $old['amount'] || $kind !== $old['kind']) {
                $breakdown = DebtPayments::defaultBreakdown(
                    $kind,
                    $amount,
                    $remainingExcludingSelf,
                    $this->annualRate($sensitive),
                );
            } else {
                $breakdown = [
                    'principal_amount' => (float) $old['principal_amount'],
                    'interest_amount' => (float) $old['interest_amount'],
                    'fee_amount' => (float) $old['fee_amount'],
                ];
            }

            $rows[$index] = [
                'id' => $old['id'],
                'kind' => $kind,
                'kind_explicit' => $kindExplicit,
                'period' => $period,
                'paid_at' => array_key_exists('paidAt', $validated) ? $validated['paidAt'] : $old['paid_at'],
                'amount' => $amount,
                'source' => $validated['source'] ?? $old['source'],
                'note' => array_key_exists('note', $validated)
                    ? $this->cleanNote($validated['note'])
                    : $old['note'],
                ...$breakdown,
            ];

            $sensitive['paid_amount'] = $this->adjustPaidAmount(
                $sensitive,
                $breakdown['principal_amount'] - (float) $old['principal_amount'],
            );

            return [$sensitive, $rows];
        });
    }

    public function deletePayment(User $user, int|string $id, string $paymentId): array
    {
        return $this->mutatePayments($user, $id, function (array $sensitive, array $rows) use ($paymentId) {
            $index = $this->findPaymentIndex($rows, $paymentId);
            $removed = $rows[$index];
            array_splice($rows, $index, 1);

            $sensitive['paid_amount'] = $this->adjustPaidAmount(
                $sensitive,
                -(float) $removed['principal_amount'],
            );

            return [$sensitive, $rows];
        });
    }

    /**
     * Persist that a suspected-duplicate warning was reviewed and the
     * underlying records are correct. This only hides that exact warning;
     * payments, budget items and amounts are never changed here.
     */
    public function dismissDuplicateWarning(User $user, int|string $id, string $key): array
    {
        $household = $this->requireHousehold($user);
        HouseholdRole::ensureCanEdit($user);

        return DB::transaction(function () use ($user, $household, $id, $key) {
            $d = $this->findAccessibleDebtForUpdate($user, $id);
            $sensitive = $this->crypto->debtResolved($d, $household);
            $keys = $sensitive['dismissed_duplicate_warnings'] ?? [];
            $keys = is_array($keys)
                ? array_values(array_unique(array_filter($keys, fn ($item) => is_string($item) && $item !== '')))
                : [];
            if (! in_array($key, $keys, true)) {
                $keys[] = $key;
            }
            // Bound the encrypted payload while keeping the newest decisions.
            $sensitive['dismissed_duplicate_warnings'] = array_slice($keys, -500);

            $this->crypto->persistDebt($d, $household, $sensitive);
            $d->save();

            return $this->crypto->formatDebt($d, $household);
        });
    }

    /**
     * Atomic read-modify-write of a debt's payment list: the debt row is
     * locked for the transaction so two concurrent recordings cannot both
     * pass the duplicate check. Legacy rows are normalised (stable id,
     * kind, breakdown) and persisted in that form; rows that cannot be
     * understood are preserved verbatim. paidInstallmentMonths and status
     * are re-derived after every payment mutation.
     *
     * @param  callable(array, array): array{0: array, 1: array}  $mutator
     */
    private function mutatePayments(User $user, int|string $id, callable $mutator): array
    {
        $household = $this->requireHousehold($user);
        // Same rule as DebtPolicy::update; the household.editor route
        // middleware already blocks reader/partial members, this is the
        // service-level guard for the dedicated endpoints.
        HouseholdRole::ensureCanEdit($user);

        return DB::transaction(function () use ($user, $household, $id, $mutator) {
            $d = $this->findAccessibleDebtForUpdate($user, $id);
            $sensitive = $this->crypto->debtResolved($d, $household);

            $raw = $sensitive['installment_payments'] ?? [];
            $split = DebtPayments::splitValidRows(is_array($raw) ? $raw : [], $d->id);

            [$sensitive, $rows] = $mutator($sensitive, $split['valid']);

            $sensitive['installment_payments'] = [...array_values($rows), ...$split['invalid']];
            $sensitive['paid_installment_months'] = DebtPayments::derivePaidMonths($rows);
            $sensitive['status'] = DebtPayments::deriveStatus(
                (float) ($sensitive['paid_amount'] ?? 0),
                (float) ($sensitive['target_amount'] ?? 0),
            );

            $this->crypto->persistDebt($d, $household, $sensitive);
            $d->save();

            return $this->crypto->formatDebt($d, $household);
        });
    }

    private function requireHousehold(User $user): Household
    {
        if ($user->household === null) {
            throw new AuthorizationException('Nincs háztartás a felhasználóhoz rendelve.');
        }

        return $user->household;
    }

    private function accessibleDebtsQuery(User $user, ?int $walletId = null): Builder
    {
        $query = Debt::query()->accessibleTo($user);

        if ($walletId !== null) {
            $query->where('wallet_id', $walletId);
        }

        return $query;
    }

    private function findAccessibleDebt(User $user, int|string $id): Debt
    {
        return $this->accessibleDebtsQuery($user)->findOrFail($id);
    }

    private function findAccessibleDebtForUpdate(User $user, int|string $id): Debt
    {
        return $this->accessibleDebtsQuery($user)->lockForUpdate()->findOrFail($id);
    }

    private function sensitiveFromValidated(array $validated, array $base): array
    {
        return $this->mergeBudgetFields($base, $validated, null);
    }

    private function mergeBudgetFields(array $sensitive, array $validated, int|string|null $debtId): array
    {
        if (array_key_exists('budgetSyncEnabled', $validated)) {
            $sensitive['budget_sync_enabled'] = (bool) $validated['budgetSyncEnabled'];
        }
        if (array_key_exists('budgetStartYear', $validated)) {
            $sensitive['budget_start_year'] = $validated['budgetStartYear'];
        }
        if (array_key_exists('budgetStartMonth', $validated)) {
            $sensitive['budget_start_month'] = $validated['budgetStartMonth'];
        }
        if (array_key_exists('installmentPayments', $validated)) {
            $rawExisting = $sensitive['installment_payments'] ?? [];
            $split = DebtPayments::splitValidRows(is_array($rawExisting) ? $rawExisting : [], $debtId);
            $rows = $this->convertGenericPaymentRows(
                $validated['installmentPayments'],
                $split['valid'],
                $sensitive,
            );
            // Unreadable legacy rows stay untouched in the payload.
            $sensitive['installment_payments'] = [...$rows, ...$split['invalid']];
            // Derived from the rows, so an explicit extra payment does
            // not mark the month's instalment as paid.
            $sensitive['paid_installment_months'] = DebtPayments::derivePaidMonths($rows);
        } elseif (array_key_exists('paidInstallmentMonths', $validated)) {
            $sensitive['paid_installment_months'] = array_values($validated['paidInstallmentMonths']);
        }

        return $sensitive;
    }

    /**
     * Convert a generic-update installmentPayments payload to stored rows.
     *
     * Rows are matched to the existing ones (by id, else by content) so a
     * whole-list resend keeps ids, classification and breakdown stable —
     * in particular an unclassified legacy row resent with its formatted
     * kind stays unclassified instead of silently becoming an explicit
     * extra payment. Payloads without explicit kinds (the previous
     * frontend) keep working unchanged; payloads that do classify rows
     * explicitly cannot create a second instalment for a period that
     * already has one (or an unclassified legacy row). Pre-existing
     * duplicates resent unchanged are kept and only flagged via
     * kindExplicit, never deleted.
     *
     * @param  array<int, array<string, mixed>>  $incoming
     * @param  array<int, array<string, mixed>>  $existing  stored-shape rows
     * @return array<int, array<string, mixed>> stored-shape rows
     */
    private function convertGenericPaymentRows(array $incoming, array $existing, array $sensitive): array
    {
        $usedExisting = [];
        $rows = [];
        $triggers = [];

        foreach (array_values($incoming) as $index => $row) {
            $matched = null;
            $matchedIndex = null;
            $suppliedId = $row['id'] ?? null;
            foreach ($existing as $i => $candidate) {
                if (isset($usedExisting[$i])) {
                    continue;
                }
                $byId = is_string($suppliedId) && $candidate['id'] === $suppliedId;
                $byContent = $suppliedId === null
                    && $candidate['period'] === (string) ($row['period'] ?? '')
                    && $candidate['paid_at'] === ($row['paidAt'] ?? null)
                    && (float) $candidate['amount'] === round((float) ($row['amount'] ?? 0), 2)
                    && $candidate['source'] === ($row['source'] ?? 'budget')
                    && $candidate['note'] === $this->cleanNote($row['note'] ?? null);
                if ($byId || $byContent) {
                    $matched = $candidate;
                    $matchedIndex = $i;
                    break;
                }
            }
            if ($matchedIndex !== null) {
                $usedExisting[$matchedIndex] = true;
            }

            $amount = round((float) ($row['amount'] ?? 0), 2);
            $source = in_array($row['source'] ?? '', DebtPayments::SOURCES, true)
                ? (string) $row['source']
                : 'budget';
            $kindSupplied = in_array($row['kind'] ?? null, DebtPayments::KINDS, true);
            $kindExplicitSupplied = array_key_exists('kindExplicit', $row);

            if ($matched !== null) {
                $kind = $kindSupplied ? $row['kind'] : $matched['kind'];
                if ($kindExplicitSupplied) {
                    $kindExplicit = (bool) $row['kindExplicit'];
                } elseif ($kindSupplied && $kind !== $matched['kind']) {
                    $kindExplicit = true;
                } else {
                    $kindExplicit = (bool) $matched['kind_explicit'];
                }
            } else {
                $kind = $kindSupplied
                    ? $row['kind']
                    : ($source === 'debt_pay' ? DebtPayments::KIND_EXTRA : DebtPayments::KIND_INSTALLMENT);
                $kindExplicit = $kindSupplied
                    ? ($kindExplicitSupplied ? (bool) $row['kindExplicit'] : true)
                    : false;
            }

            if ($this->hasBreakdownInput($row)) {
                $breakdown = $this->resolveBreakdown(
                    $row,
                    $kind,
                    $amount,
                    $this->remainingBefore($sensitive),
                    $this->annualRate($sensitive),
                    $matched,
                    "installmentPayments.{$index}.principalAmount",
                );
            } elseif ($matched !== null) {
                $breakdown = [
                    'principal_amount' => (float) $matched['principal_amount'],
                    'interest_amount' => (float) $matched['interest_amount'],
                    'fee_amount' => (float) $matched['fee_amount'],
                ];
                if ($amount !== (float) $matched['amount']) {
                    $breakdown['principal_amount'] = round(max(
                        0.0,
                        $amount - $breakdown['interest_amount'] - $breakdown['fee_amount'],
                    ), 2);
                }
            } else {
                // Generic-update rows historically counted in full
                // towards paidAmount (the caller sends paidAmount), so
                // no interest estimate is invented here; the dedicated
                // payment endpoints do the estimating.
                $breakdown = [
                    'principal_amount' => $amount,
                    'interest_amount' => 0.0,
                    'fee_amount' => 0.0,
                ];
            }

            $rows[] = [
                'id' => $matched['id']
                    ?? (is_string($suppliedId) && Str::isUuid($suppliedId) ? $suppliedId : (string) Str::uuid()),
                'kind' => $kind,
                'kind_explicit' => $kindExplicit,
                'period' => (string) ($row['period'] ?? ''),
                'paid_at' => isset($row['paidAt']) && $row['paidAt'] !== '' ? (string) $row['paidAt'] : null,
                'amount' => $amount,
                'source' => $source,
                'note' => $this->cleanNote($row['note'] ?? null),
                ...$breakdown,
            ];

            // A row triggers the duplicate check when this payload newly
            // places an explicitly classified instalment into a period:
            // a brand-new row, or an existing row reclassified into an
            // explicit instalment. Unchanged resends never trigger.
            $reclassified = $matched !== null
                && $kindSupplied
                && $kind === DebtPayments::KIND_INSTALLMENT
                && $kindExplicit
                && (! $matched['kind_explicit'] || $matched['kind'] !== DebtPayments::KIND_INSTALLMENT);
            if ($kind === DebtPayments::KIND_INSTALLMENT && $kindExplicit
                && ($matched === null || $reclassified)) {
                $triggers[] = $index;
            }
        }

        foreach ($triggers as $index) {
            foreach ($rows as $i => $candidate) {
                if ($i !== $index
                    && $candidate['period'] === $rows[$index]['period']
                    && DebtPayments::blocksInstallment($candidate)) {
                    $this->throwDuplicateInstallment($rows[$index]['period'], $candidate);
                }
            }
        }

        return $rows;
    }

    /**
     * Principal/interest/fee split for a payment. Without any breakdown
     * input the defaults apply (extra: all principal; instalment:
     * estimated interest). With partial input the missing part is the
     * remainder (on patch, parts not supplied keep their old values).
     * A supplied breakdown must add up to the amount.
     *
     * @param  array<string, mixed>|null  $existingRow  stored-shape row being patched
     * @return array{principal_amount: float, interest_amount: float, fee_amount: float}
     */
    private function resolveBreakdown(
        array $input,
        string $kind,
        float $amount,
        float $remainingBefore,
        ?float $annualRate,
        ?array $existingRow = null,
        string $errorKey = 'principalAmount',
    ): array {
        if (! $this->hasBreakdownInput($input)) {
            return DebtPayments::defaultBreakdown($kind, $amount, $remainingBefore, $annualRate);
        }

        $principal = $input['principalAmount'] ?? null;
        $interest = $input['interestAmount'] ?? null;
        $fee = $input['feeAmount'] ?? null;

        if ($existingRow !== null) {
            $principal ??= (float) $existingRow['principal_amount'];
            $interest ??= (float) $existingRow['interest_amount'];
            $fee ??= (float) $existingRow['fee_amount'];
        } else {
            $fee ??= 0.0;
            if ($principal === null && $interest === null) {
                $interest = DebtPayments::defaultBreakdown(
                    $kind,
                    $amount,
                    $remainingBefore,
                    $annualRate,
                )['interest_amount'];
            }
            $principal ??= round($amount - (float) $interest - (float) $fee, 2);
            $interest ??= round($amount - (float) $principal - (float) $fee, 2);
        }

        $breakdown = [
            'principal_amount' => round((float) $principal, 2),
            'interest_amount' => round((float) $interest, 2),
            'fee_amount' => round((float) $fee, 2),
        ];

        $sum = array_sum($breakdown);
        if (min($breakdown) < 0 || abs($sum - $amount) > 0.01) {
            throw ValidationException::withMessages([
                $errorKey => ['A tőke, kamat és díj összegének meg kell egyeznie a befizetett összeggel.'],
            ]);
        }

        return $breakdown;
    }

    private function hasBreakdownInput(array $input): bool
    {
        return ($input['principalAmount'] ?? null) !== null
            || ($input['interestAmount'] ?? null) !== null
            || ($input['feeAmount'] ?? null) !== null;
    }

    private function blockingPaymentForPeriod(array $rows, string $period): ?array
    {
        foreach ($rows as $row) {
            if ($row['period'] === $period && DebtPayments::blocksInstallment($row)) {
                return $row;
            }
        }

        return null;
    }

    private function throwDuplicateInstallment(string $period, array $existing): never
    {
        throw new HttpResponseException(response()->json([
            'message' => "A(z) {$period} hónapra már van rögzített törlesztőrészlet. "
                .'Ha ez külön előtörlesztés, rögzítsd előtörlesztésként.',
            'existingPayment' => DebtPayments::formatRow($existing),
        ], 409));
    }

    private function findPaymentIndex(array $rows, string $paymentId): int
    {
        foreach ($rows as $index => $row) {
            if ($row['id'] === $paymentId) {
                return $index;
            }
        }

        throw new HttpResponseException(response()->json([
            'message' => 'A befizetés nem található.',
        ], 404));
    }

    private function adjustPaidAmount(array $sensitive, float $principalDelta): float
    {
        return round(max(0.0, (float) ($sensitive['paid_amount'] ?? 0) + $principalDelta), 2);
    }

    private function remainingBefore(array $sensitive): float
    {
        return max(
            0.0,
            (float) ($sensitive['target_amount'] ?? 0) - (float) ($sensitive['paid_amount'] ?? 0),
        );
    }

    private function annualRate(array $sensitive): ?float
    {
        return isset($sensitive['annual_interest_rate'])
            ? (float) $sensitive['annual_interest_rate']
            : null;
    }

    private function cleanNote(mixed $note): ?string
    {
        return is_string($note) && trim($note) !== '' ? trim($note) : null;
    }

    private function resolveWalletForMutation(User $user, ?int $walletId): Wallet
    {
        if ($walletId !== null) {
            return Wallet::query()
                ->accessibleTo($user)
                ->where('household_id', $user->household_id)
                ->findOrFail($walletId);
        }

        return $this->wallets->ensureSharedWallet($this->requireHousehold($user));
    }
}
