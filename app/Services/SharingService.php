<?php

namespace App\Services;

use App\Models\Household;
use App\Models\HouseholdSettlement;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Utility;
use App\Models\UtilitySettlement;
use App\Models\Wallet;
use App\Support\HouseholdRole;
use App\Support\UtilitySplitParticipants;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Additive cost-sharing / settlement layer.
 *
 * Default mode is fully_shared: nothing is computed automatically and the
 * settlement balance stays empty, exactly like before this feature existed.
 * In separate/partial mode (or when a payer/rule is given explicitly) the
 * server computes who bears which part of a paid expense (bearer_shares);
 * the settlement balance nets payer vs. bearers minus recorded settlements.
 * Private-wallet transactions never take part.
 */
class SharingService
{
    public const MODE_FULLY_SHARED = 'fully_shared';

    public const MODES = [self::MODE_FULLY_SHARED, 'separate', 'partial'];

    public const RULES = ['equal', 'income', 'fixed', 'own'];

    public function __construct(
        private readonly UtilityBalanceService $utilityBalance,
        private readonly EncryptedRecordService $crypto,
    ) {}

    public static function defaults(): array
    {
        return [
            'mode' => self::MODE_FULLY_SHARED,
            'category_rules' => [],
            'member_incomes' => [],
            'fixed_contributions' => [],
        ];
    }

    public function resolve(Household $household): array
    {
        $stored = is_array($household->sharing_settings) ? $household->sharing_settings : [];

        return $this->normalize($stored, self::defaults());
    }

    /**
     * Validate + normalize a settings payload (flat or nested under
     * "sharing", snake_case or camelCase keys), merged over the current
     * settings so a partial PUT keeps the rest.
     */
    public function validateSettings(Household $household, array $input): array
    {
        if (isset($input['sharing']) && is_array($input['sharing'])) {
            $input = $input['sharing'];
        }

        $settings = $this->normalize($input, $this->resolve($household));
        $memberIds = $this->members($household)->pluck('id')->map(fn ($id) => (int) $id)->all();

        $errors = [];

        if (! in_array($settings['mode'], self::MODES, true)) {
            $errors['mode'] = 'Érvénytelen megosztási mód.';
        }

        foreach ($settings['category_rules'] as $category => $rule) {
            if (! is_string($category) || trim($category) === '' || mb_strlen($category) > 255) {
                $errors['category_rules'] = 'Érvénytelen kategória a megosztási szabályokban.';
            }
            if (! in_array($rule, self::RULES, true)) {
                $errors['category_rules'] = 'Érvénytelen megosztási szabály: '.$rule;
            }
        }

        foreach (['member_incomes', 'fixed_contributions'] as $key) {
            foreach ($settings[$key] as $userId => $value) {
                if (! in_array((int) $userId, $memberIds, true)) {
                    $errors[$key] = 'Csak a háztartás (nem részleges) tagjai szerepelhetnek.';
                }
                if (! is_numeric($value) || (float) $value < 0) {
                    $errors[$key] = 'Az összegek nem lehetnek negatívak.';
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        // Persist numeric member maps as floats keyed by user id string.
        foreach (['member_incomes', 'fixed_contributions'] as $key) {
            $settings[$key] = collect($settings[$key])
                ->mapWithKeys(fn ($value, $userId) => [(string) (int) $userId => (float) $value])
                ->all();
        }

        return $settings;
    }

    public function updateSettings(Household $household, array $input): array
    {
        $settings = $this->validateSettings($household, $input);
        $household->forceFill(['sharing_settings' => $settings])->save();

        return $settings;
    }

    /** Household members who take part in sharing (partial members never do). */
    public function members(Household $household): Collection
    {
        return User::query()
            ->where('household_id', $household->id)
            ->where('role', '!=', HouseholdRole::PARTIAL)
            ->orderBy('id')
            ->get();
    }

    /**
     * Compute payer / rule / bearer shares for a transaction being created
     * or updated. $input may carry payerUserId and/or sharingRule.
     * $amount/$category are the resolved (decrypted) values.
     */
    public function applyToTransaction(
        Transaction $transaction,
        Household $household,
        User $actor,
        ?Wallet $wallet,
        array $input,
        float $amount,
        string $category,
    ): void {
        $explicitPayer = array_key_exists('payerUserId', $input) && $input['payerUserId'] !== null
            ? (int) $input['payerUserId'] : null;
        $explicitRule = array_key_exists('sharingRule', $input) && $input['sharingRule'] !== null && $input['sharingRule'] !== ''
            ? (string) $input['sharingRule'] : null;

        if ($explicitRule !== null && ! in_array($explicitRule, self::RULES, true)) {
            throw ValidationException::withMessages(['sharingRule' => 'Érvénytelen megosztási szabály.']);
        }
        if ($explicitPayer !== null) {
            $this->requireMember($household, $explicitPayer, 'payerUserId');
        }

        $settings = $this->resolve($household);
        $categoryRule = $settings['category_rules'][$category] ?? null;
        $isPrivateWallet = $wallet !== null && ! $wallet->is_shared;

        $shouldCompute = $transaction->type === 'expense'
            && ! $isPrivateWallet
            && (
                $explicitPayer !== null
                || $explicitRule !== null
                || $transaction->payer_user_id !== null
                || $settings['mode'] !== self::MODE_FULLY_SHARED
            );

        if (! $shouldCompute) {
            // Fully shared default (and income / private wallet): unchanged,
            // no payer or shares are invented.
            $transaction->payer_user_id = null;
            $transaction->sharing_rule = null;
            $transaction->bearer_shares = null;

            return;
        }

        $payerId = $explicitPayer ?? $transaction->payer_user_id ?? $actor->id;
        $this->requireMember($household, (int) $payerId, 'payerUserId');

        $rule = $explicitRule ?? $transaction->sharing_rule ?? $categoryRule ?? 'equal';
        if (! in_array($rule, self::RULES, true)) {
            $rule = 'equal';
        }

        $transaction->payer_user_id = (int) $payerId;
        $transaction->sharing_rule = $rule;
        $transaction->bearer_shares = $this->computeShares($household, $settings, $rule, (int) $payerId, $amount);
    }

    /**
     * Bearer shares [{user_id, amount}] summing exactly to $amount
     * (rounding remainder lands on the last member).
     */
    public function computeShares(Household $household, array $settings, string $rule, int $payerId, float $amount): array
    {
        if ($rule === 'own') {
            return [['user_id' => $payerId, 'amount' => round($amount, 2)]];
        }

        $members = $this->members($household);
        if ($members->isEmpty()) {
            return [['user_id' => $payerId, 'amount' => round($amount, 2)]];
        }

        $weights = match ($rule) {
            'income' => $this->weightsFrom($members, $settings['member_incomes'] ?? [], requirePositive: true),
            'fixed' => $this->weightsFrom($members, $settings['fixed_contributions'] ?? [], requirePositive: false),
            default => null,
        };
        // Missing/zero configuration falls back to an equal split.
        $weights ??= $members->mapWithKeys(fn (User $m) => [$m->id => 1.0])->all();

        $totalWeight = array_sum($weights);
        $shares = [];
        $allocated = 0.0;
        $memberList = $members->values();

        foreach ($memberList as $index => $member) {
            if ($index === $memberList->count() - 1) {
                $share = round($amount - $allocated, 2);
            } else {
                $share = round($amount * ($weights[$member->id] / $totalWeight), 2);
                $allocated += $share;
            }
            $shares[] = ['user_id' => (int) $member->id, 'amount' => $share];
        }

        return $shares;
    }

    /**
     * Net settlement balances: for every paid shared expense each bearer
     * owes the payer their share; recorded settlements reduce the debt.
     * Private-wallet transactions are excluded.
     *
     * @return array<int, array{from_user_id:int, from_name:string, to_user_id:int, to_name:string, amount:float}>
     */
    public function balances(Household $household): array
    {
        $net = []; // net[fromId][toId] = amount from owes to

        $transactions = Transaction::query()
            ->where('household_id', $household->id)
            ->where('type', 'expense')
            ->whereNotNull('paid_date')
            ->whereNotNull('payer_user_id')
            ->whereNotNull('bearer_shares')
            ->where(function ($query) {
                $query->whereNull('wallet_id')
                    ->orWhereHas('wallet', fn ($wallet) => $wallet->where('is_shared', true));
            })
            ->get();

        foreach ($transactions as $transaction) {
            foreach ((array) $transaction->bearer_shares as $share) {
                $bearerId = (int) ($share['user_id'] ?? 0);
                $shareAmount = (float) ($share['amount'] ?? 0);
                if ($bearerId === 0 || $bearerId === (int) $transaction->payer_user_id || $shareAmount == 0.0) {
                    continue;
                }
                $net[$bearerId][(int) $transaction->payer_user_id] =
                    ($net[$bearerId][(int) $transaction->payer_user_id] ?? 0.0) + $shareAmount;
            }
        }

        foreach (HouseholdSettlement::where('household_id', $household->id)->get() as $settlement) {
            $net[(int) $settlement->from_user_id][(int) $settlement->to_user_id] =
                ($net[(int) $settlement->from_user_id][(int) $settlement->to_user_id] ?? 0.0) - (float) $settlement->amount;
        }

        $names = User::query()
            ->where('household_id', $household->id)
            ->get()
            ->mapWithKeys(fn (User $u) => [$u->id => $this->displayName($u)])
            ->all();

        $balances = [];
        $seen = [];
        foreach ($net as $fromId => $debts) {
            foreach ($debts as $toId => $amount) {
                $pairKey = min($fromId, $toId).'-'.max($fromId, $toId);
                if (isset($seen[$pairKey])) {
                    continue;
                }
                $seen[$pairKey] = true;

                $owed = round($amount - ($net[$toId][$fromId] ?? 0.0), 2);
                if ($owed > 0) {
                    $balances[] = $this->balanceRow($fromId, $toId, $owed, $names);
                } elseif ($owed < 0) {
                    $balances[] = $this->balanceRow($toId, $fromId, -$owed, $names);
                }
            }
        }

        usort($balances, fn ($a, $b) => $b['amount'] <=> $a['amount']);

        return $balances;
    }

    public function settlementsPayload(Household $household, ?User $viewer = null): array
    {
        $names = User::query()
            ->where('household_id', $household->id)
            ->get()
            ->mapWithKeys(fn (User $u) => [$u->id => $this->displayName($u)])
            ->all();

        $history = HouseholdSettlement::query()
            ->where('household_id', $household->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (HouseholdSettlement $s) => [
                'id' => $s->id,
                'from_user_id' => (int) $s->from_user_id,
                'from_name' => $names[(int) $s->from_user_id] ?? '',
                'to_user_id' => (int) $s->to_user_id,
                'to_name' => $names[(int) $s->to_user_id] ?? '',
                'amount' => (float) $s->amount,
                'note' => $s->note,
                'created_by' => $s->created_by !== null ? (int) $s->created_by : null,
                'created_at' => $s->created_at?->toIso8601String(),
            ])
            ->all();

        return [
            'balances' => $this->balances($household),
            'history' => $history,
            'sharing' => $this->resolve($household),
            'utility_split' => $this->utilitySplitPayload($household, $viewer),
        ];
    }

    /**
     * Open utility-split months for the dashboard, viewer-independent
     * (always from the household side): a positive net_amount means the
     * partner owes the household, negative means the household owes the
     * partner. Months with a recorded UtilitySettlement are closed and
     * excluded; months where nothing is owed yet are not listed. Each
     * open month also carries the multi-participant balances, settling
     * transfers and per-bill breakdown. A partial viewer only sees
     * their own balance, transfers and shares.
     */
    public function utilitySplitPayload(Household $household, ?User $viewer = null): array
    {
        $partner = $household->utility_split_partner_id !== null
            ? User::query()->where('household_id', $household->id)->find($household->utility_split_partner_id)
            : null;

        $names = User::query()
            ->where('household_id', $household->id)
            ->get()
            ->mapWithKeys(fn (User $u) => [(int) $u->id => $this->displayName($u)])
            ->all();

        $participants = array_map(function (array $p) use ($names) {
            $isGroup = UtilitySplitParticipants::isGroup($p);

            return [
                'participant_id' => UtilitySplitParticipants::participantId($p),
                'user_id' => $isGroup ? null : (int) $p['user_id'],
                'name' => $isGroup ? (string) $p['name'] : ($names[(int) $p['user_id']] ?? ''),
                'is_group' => $isGroup,
                'member_user_ids' => UtilitySplitParticipants::memberIdsOf($p),
                'percent' => $p['percent'],
            ];
        }, $household->utilitySplitParticipants());

        $participantCount = count($participants);
        $isPartialViewer = $viewer !== null && $viewer->role === HouseholdRole::PARTIAL;
        if ($isPartialViewer) {
            $participants = array_values(array_filter(
                $participants,
                fn (array $p) => $p['user_id'] === (int) $viewer->id,
            ));
        }

        $payload = [
            'enabled' => (bool) $household->utility_split_enabled,
            'partner' => $partner !== null
                ? ['id' => (int) $partner->id, 'name' => $this->displayName($partner)]
                : null,
            // Household default ratio for new bills; each open month
            // is computed from the bills' own snapshots.
            'partner_share_percent' => $household->utilityPartnerSharePercent(),
            'participants' => $participants,
            'open_months' => [],
            'total_net_amount' => 0.0,
        ];

        // Months are computed when the split is on and there is a
        // partner or at least two participants; otherwise there is
        // nothing to split.
        if (! $payload['enabled'] || ($partner === null && $participantCount < 2)) {
            return $payload;
        }

        $settledMonths = UtilitySettlement::query()
            ->where('household_id', $household->id)
            ->get()
            ->mapWithKeys(fn (UtilitySettlement $s) => [sprintf('%04d-%02d', $s->year, $s->month) => true])
            ->all();

        $billsByMonth = Utility::query()
            ->where('household_id', $household->id)
            ->orderBy('due_date')
            ->get()
            ->groupBy(fn (Utility $bill) => substr((string) $bill->due_date, 0, 7));

        $totalNet = 0.0;
        foreach ($billsByMonth as $monthKey => $bills) {
            if (isset($settledMonths[$monthKey]) || ! preg_match('/^(\d{4})-(\d{2})$/', (string) $monthKey, $m)) {
                continue;
            }

            $ledger = $this->utilityBalance->multiLedger($bills, $household, $this->crypto);
            if ($ledger['transfers'] === []
                && $ledger['partner_owes'] == 0.0
                && $ledger['household_owes'] == 0.0) {
                continue;
            }

            $netAmount = round($ledger['partner_owes'] - $ledger['household_owes'], 2);
            $month = [
                'year' => (int) $m[1],
                'month' => (int) $m[2],
                'net_amount' => $netAmount,
                'partner_owes' => $ledger['partner_owes'],
                'household_owes' => $ledger['household_owes'],
                'participant_balances' => $ledger['participants'],
                'transfers' => $ledger['transfers'],
                'breakdown' => $ledger['breakdown'],
                'unpaid_bills' => $ledger['unpaid_bills'],
            ];

            if ($isPartialViewer) {
                $month = $this->filterMonthForPartialViewer($month, (int) $viewer->id);
            }

            $payload['open_months'][] = $month;
            $totalNet += $netAmount;
        }

        $payload['total_net_amount'] = round($totalNet, 2);

        return $payload;
    }

    /**
     * A partial member only sees their own utility position: their
     * balance row, transfers involving them, and their own share of
     * each bill they paid or share in.
     */
    private function filterMonthForPartialViewer(array $month, int $viewerId): array
    {
        $month['participant_balances'] = array_values(array_filter(
            $month['participant_balances'],
            fn (array $p) => $p['user_id'] === $viewerId,
        ));
        $month['transfers'] = array_values(array_filter(
            $month['transfers'],
            fn (array $t) => $t['from_user_id'] === $viewerId || $t['to_user_id'] === $viewerId,
        ));

        foreach (['breakdown', 'unpaid_bills'] as $key) {
            $items = [];
            foreach ($month[$key] as $item) {
                $ownShares = array_values(array_filter(
                    $item['shares'],
                    fn (array $share) => $share['user_id'] === $viewerId,
                ));
                if ($item['paid_by_user_id'] === $viewerId || $ownShares !== []) {
                    $item['shares'] = $ownShares;
                    $items[] = $item;
                }
            }
            $month[$key] = $items;
        }

        return $month;
    }

    /** Record a settlement payment (not a transaction). */
    public function recordSettlement(Household $household, User $actor, array $input): HouseholdSettlement
    {
        $fromId = isset($input['fromUserId']) ? (int) $input['fromUserId'] : (isset($input['from_user_id']) ? (int) $input['from_user_id'] : 0);
        $toId = isset($input['toUserId']) ? (int) $input['toUserId'] : (isset($input['to_user_id']) ? (int) $input['to_user_id'] : 0);
        $amount = isset($input['amount']) ? (float) $input['amount'] : 0.0;

        $this->requireMember($household, $fromId, 'fromUserId');
        $this->requireMember($household, $toId, 'toUserId');

        if ($fromId === $toId) {
            throw ValidationException::withMessages(['toUserId' => 'Ugyanannak a tagnak nem lehet elszámolni.']);
        }
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Az összegnek pozitívnak kell lennie.']);
        }

        return HouseholdSettlement::create([
            'household_id' => $household->id,
            'from_user_id' => $fromId,
            'to_user_id' => $toId,
            'amount' => round($amount, 2),
            'note' => isset($input['note']) && $input['note'] !== '' ? (string) $input['note'] : null,
            'created_by' => $actor->id,
        ]);
    }

    private function balanceRow(int $fromId, int $toId, float $amount, array $names): array
    {
        return [
            'from_user_id' => $fromId,
            'from_name' => $names[$fromId] ?? '',
            'to_user_id' => $toId,
            'to_name' => $names[$toId] ?? '',
            'amount' => $amount,
        ];
    }

    private function displayName(User $user): string
    {
        $name = trim(($user->first_name ?? '').' '.($user->last_name ?? ''));

        return $name !== '' ? $name : (string) $user->username;
    }

    private function requireMember(Household $household, int $userId, string $field): User
    {
        $member = User::query()
            ->where('household_id', $household->id)
            ->where('role', '!=', HouseholdRole::PARTIAL)
            ->find($userId);

        if ($member === null) {
            throw ValidationException::withMessages([
                $field => 'Csak a háztartás (nem részleges) tagja lehet.',
            ]);
        }

        return $member;
    }

    /**
     * Proportional weights from a member map, or null (=> equal fallback)
     * when any member is missing, the total is zero, or — for income —
     * any member's value is zero.
     */
    private function weightsFrom(Collection $members, array $map, bool $requirePositive): ?array
    {
        $weights = [];
        foreach ($members as $member) {
            $key = (string) $member->id;
            if (! array_key_exists($key, $map) && ! array_key_exists($member->id, $map)) {
                return null;
            }
            $value = (float) ($map[$key] ?? $map[$member->id]);
            if ($value < 0 || ($requirePositive && $value == 0.0)) {
                return null;
            }
            $weights[$member->id] = $value;
        }

        return array_sum($weights) > 0 ? $weights : null;
    }

    private function normalize(array $input, array $base): array
    {
        $mode = $input['mode'] ?? $base['mode'];
        if ($mode === 'partially_shared') {
            $mode = 'partial';
        }

        return [
            'mode' => is_string($mode) ? $mode : $base['mode'],
            'category_rules' => $this->arrayValue($input, ['category_rules', 'categoryRules'], $base['category_rules']),
            'member_incomes' => $this->arrayValue($input, ['member_incomes', 'memberIncomes'], $base['member_incomes']),
            'fixed_contributions' => $this->arrayValue($input, ['fixed_contributions', 'fixedContributions'], $base['fixed_contributions']),
        ];
    }

    private function arrayValue(array $input, array $keys, array $fallback): array
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $input)) {
                return is_array($input[$key]) ? $input[$key] : [];
            }
        }

        return $fallback;
    }
}
