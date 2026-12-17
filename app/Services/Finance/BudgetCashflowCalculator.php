<?php

namespace App\Services\Finance;

use App\Models\Household;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Utility;
use App\Models\Wallet;
use App\Services\EncryptedRecordService;
use App\Services\SavingService;
use App\Services\TransactionSensitiveData;
use App\Services\UtilityBalanceService;
use App\Services\WalletProvisioningService;
use App\Support\UtilitySplit;
use App\Support\UtilitySplitParticipants;
use Carbon\Carbon;

class BudgetCashflowCalculator
{
    public function __construct(
        private readonly TransactionSensitiveData $sensitive,
        private readonly EncryptedRecordService $crypto,
        private readonly SavingService $savings,
        private readonly WalletProvisioningService $wallets,
    ) {}

    public function compute(User $user, ?int $walletId = null, ?int $year = null, ?int $month = null): array
    {
        $household = $user->household;
        if ($household === null) {
            return $this->emptyMetrics();
        }

        $now = now();
        $year = $year ?? (int) $now->year;
        $month = $month ?? (int) $now->month;
        $monthPrefix = sprintf('%04d-%02d', $year, $month);

        $wallet = $this->resolveWallet($user, $walletId);
        $transactions = Transaction::query()
            ->accessibleTo($user)
            ->where('wallet_id', $wallet->id)
            ->with('items')
            ->get();

        $monthTransactions = $transactions->filter(
            fn (Transaction $t) => str_starts_with((string) $t->due_date, $monthPrefix),
        );

        $goalRows = $this->savings->buildGoalBudgetRowsForMonth($user, $wallet->id, $month, $year);

        $monthExpenses = $monthTransactions
            ->where('type', 'expense')
            ->where('is_reserve', false)
            ->values();

        $monthReserves = $monthTransactions
            ->where('is_reserve', true)
            ->values();

        $monthIncomes = $monthTransactions
            ->where('type', 'income')
            ->where('is_reserve', false)
            ->values();

        $monthlyBills = Utility::query()
            ->where('household_id', $household->id)
            ->where('due_date', 'like', $monthPrefix.'%')
            ->get()
            ->filter(fn (Utility $u) => ! UtilityBalanceService::isLegacySettlementBill($u, $household, $this->crypto));

        $incomeReceived = (float) $monthIncomes
            ->filter(fn (Transaction $t) => $t->paid_date !== null)
            ->sum(fn (Transaction $t) => $this->sensitive->resolvedAmount($t, $household));

        $expensesSpent = (float) $monthExpenses->sum(
            fn (Transaction $t) => $this->sensitive->paidExpenseTotal($t, $household),
        );
        $goalSpent = (float) collect($goalRows)->sum(fn (array $row) => $this->ledgerSpentFromRow($row));
        $billsSpent = (float) $monthlyBills
            ->filter(fn (Utility $u) => $u->paid_date !== null)
            ->sum(fn (Utility $u) => $this->ourUtilityPortion($u, $household, $user));
        $spentThisMonth = $expensesSpent + $goalSpent + $billsSpent;

        $unpaidExpenses = (float) $monthExpenses
            ->filter(fn (Transaction $t) => $t->paid_date === null)
            ->sum(fn (Transaction $t) => $this->unpaidExpenseAmount($t, $household));

        $unpaidGoals = (float) collect($goalRows)
            ->filter(fn (array $row) => empty($row['paidDate']))
            ->sum(fn (array $row) => $this->unpaidExpenseFromRow($row));

        $unpaidBills = (float) $monthlyBills
            ->filter(fn (Utility $u) => $u->paid_date === null)
            ->sum(fn (Utility $u) => $this->ourUtilityPortion($u, $household, $user));

        $totalPending = round($unpaidExpenses + $unpaidGoals + $unpaidBills, 2);

        $unpaidReserves = (float) $monthReserves
            ->filter(fn (Transaction $t) => $t->paid_date === null)
            ->sum(fn (Transaction $t) => abs($this->sensitive->resolvedAmount($t, $household)));

        $today = Carbon::today()->toDateString();
        $overdueExpenses = (float) $monthExpenses
            ->filter(fn (Transaction $t) => $t->paid_date === null && (string) $t->due_date < $today)
            ->sum(fn (Transaction $t) => $this->unpaidExpenseAmount($t, $household));
        $overdueGoals = (float) collect($goalRows)
            ->filter(fn (array $row) => empty($row['paidDate']) && (string) ($row['dueDate'] ?? '') < $today)
            ->sum(fn (array $row) => $this->unpaidExpenseFromRow($row));
        $overdueBills = (float) $monthlyBills
            ->filter(fn (Utility $u) => $u->paid_date === null && (string) $u->due_date < $today)
            ->sum(fn (Utility $u) => $this->ourUtilityPortion($u, $household, $user));

        $totalBalance = (float) ($wallet->manual_balance ?? 0);
        $disposableRemaining = round($totalBalance - $totalPending - $unpaidReserves, 2);
        $monthlyBalance = round($incomeReceived - $spentThisMonth, 2);

        return [
            'wallet_id' => $wallet->id,
            'year' => $year,
            'month' => $month,
            'total_balance' => round($totalBalance, 2),
            'total_pending' => $totalPending,
            'unpaid_reserves' => round($unpaidReserves, 2),
            'disposable_remaining' => $disposableRemaining,
            'overdue_total' => round($overdueExpenses + $overdueGoals + $overdueBills, 2),
            'income_received' => round($incomeReceived, 2),
            'spent_this_month' => round($spentThisMonth, 2),
            'monthly_balance' => $monthlyBalance,
        ];
    }

    private function unpaidExpenseAmount(Transaction $transaction, Household $household): float
    {
        if ($transaction->paid_date !== null) {
            return 0.0;
        }

        $amount = $this->sensitive->resolvedAmount($transaction, $household);
        if ($transaction->is_budget) {
            $spent = $this->ledgerSpent($transaction, $household);

            return max(0.0, $amount - $spent);
        }

        return $amount;
    }

    private function unpaidExpenseFromRow(array $row): float
    {
        $amount = (float) ($row['amount'] ?? 0);
        if (! empty($row['isBudget'])) {
            return max(0.0, $amount - $this->ledgerSpentFromRow($row));
        }

        return $amount;
    }

    private function ledgerSpent(Transaction $transaction, Household $household): float
    {
        $sensitive = $this->sensitive->resolve($transaction, $household);

        return (float) collect($sensitive['subItems'] ?? [])
            ->sum(fn ($item) => (float) ($item['amount'] ?? 0));
    }

    private function ledgerSpentFromRow(array $row): float
    {
        return (float) collect($row['subItems'] ?? [])
            ->sum(fn ($item) => (float) ($item['amount'] ?? 0));
    }

    private function ourUtilityPortion(Utility $utility, Household $household, User $user): float
    {
        $resolved = $this->crypto->utilityResolved($utility, $household);
        $total = (float) ($resolved['total'] ?? 0);
        $splitRule = UtilitySplit::normalizeSplitRule(
            isset($resolved['split_rule']) ? (string) $resolved['split_rule'] : null,
        );

        if (! $household->utility_split_enabled) {
            return $total;
        }

        // A private owner bears the whole bill (a group owner, or an
        // owner in the viewer's group, counts as the viewer's side);
        // a participant snapshot bears by the viewer's participant
        // percent — their group's percent when they are a group
        // member (not a participant: none).
        $privateGroup = UtilitySplitParticipants::normalizePrivateOwnerParticipant(
            $resolved['privateOwnerParticipant'] ?? null,
        );
        if ($privateGroup !== null) {
            return in_array((int) $user->id, $privateGroup['memberUserIds'], true) ? $total : 0.0;
        }
        $privateOwnerUserId = $resolved['privateOwnerUserId'] ?? null;
        if ($privateOwnerUserId !== null) {
            if ((int) $privateOwnerUserId === (int) $user->id) {
                return $total;
            }
            $ownerEntry = UtilitySplitParticipants::entryForMember(
                $household->utilitySplitParticipants(),
                (int) $privateOwnerUserId,
            );

            return $ownerEntry !== null
                && UtilitySplitParticipants::isGroup($ownerEntry)
                && in_array((int) $user->id, UtilitySplitParticipants::memberIdsOf($ownerEntry), true)
                ? $total
                : 0.0;
        }
        $splitParticipants = UtilitySplitParticipants::normalizeBill($resolved['splitParticipants'] ?? null);
        if ($splitRule === UtilitySplit::RULE_SHARED && $splitParticipants !== null) {
            $entry = UtilitySplitParticipants::entryForMember($splitParticipants, (int) $user->id);

            return $entry !== null ? round($total * (float) $entry['percent'] / 100, 2) : 0.0;
        }
        if ($splitRule === UtilitySplit::RULE_HOUSEHOLD_PRIVATE && $splitParticipants !== null) {
            // Household-side participants (groups as one) share it in
            // proportion to their snapshot percents.
            $partnerId = $household->utility_split_partner_id !== null
                ? (int) $household->utility_split_partner_id
                : null;
            $householdSide = array_filter(
                $splitParticipants,
                fn (array $p) => $partnerId === null
                    || ! in_array($partnerId, UtilitySplitParticipants::memberIdsOf($p), true),
            );
            $weightSum = array_sum(array_map(fn (array $p) => (float) $p['percent'], $householdSide));
            $entry = UtilitySplitParticipants::entryForMember($householdSide, (int) $user->id);
            if ($entry === null || $weightSum <= 0) {
                return 0.0;
            }

            return round($total * (float) $entry['percent'] / $weightSum, 2);
        }

        $onHouseholdSide = $household->utility_split_partner_id === null
            || (int) $user->id !== (int) $household->utility_split_partner_id;

        if ($splitRule === UtilitySplit::RULE_SHARED) {
            // The viewer's side share by the bill's ratio snapshot
            // (legacy bills: 50%); shares sum to the total.
            $partnerSharePercent = $resolved['partnerSharePercent'] ?? null;

            return $onHouseholdSide
                ? UtilitySplit::householdShare($total, $partnerSharePercent)
                : UtilitySplit::partnerShare($total, $partnerSharePercent);
        }
        if ($splitRule === UtilitySplit::RULE_HOUSEHOLD_PRIVATE) {
            return $onHouseholdSide ? $total : 0.0;
        }
        if ($splitRule === UtilitySplit::RULE_PARTNER_PRIVATE) {
            return $onHouseholdSide ? 0.0 : $total;
        }

        return 0.0;
    }

    private function resolveWallet(User $user, ?int $walletId): Wallet
    {
        if ($walletId !== null) {
            return Wallet::query()
                ->accessibleTo($user)
                ->where('household_id', $user->household_id)
                ->findOrFail($walletId);
        }

        return $this->wallets->sharedWalletForHousehold($user->household);
    }

    private function emptyMetrics(): array
    {
        return [
            'wallet_id' => 0,
            'year' => (int) now()->year,
            'month' => (int) now()->month,
            'total_balance' => 0.0,
            'total_pending' => 0.0,
            'unpaid_reserves' => 0.0,
            'disposable_remaining' => 0.0,
            'overdue_total' => 0.0,
            'income_received' => 0.0,
            'spent_this_month' => 0.0,
            'monthly_balance' => 0.0,
        ];
    }
}
