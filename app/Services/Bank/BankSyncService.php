<?php

namespace App\Services\Bank;

use App\Models\BankConnection;
use App\Models\Household;
use App\Models\User;
use App\Models\Wallet;
use App\Services\AuditLogService;
use App\Services\PushNotifications\PushNotificationService;
use App\Services\PushNotifications\PushPayload;
use App\Services\PushNotifications\PushSender;
use App\Services\WalletProvisioningService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * MBH balance sync orchestration on top of EnableBankingClient.
 *
 * Invariants:
 *  - every query is scoped to the caller's household;
 *  - wallets.manual_balance stays the effective balance all existing
 *    calculations read: sync copies the bank balance into it, unless
 *    manual_override is on (then only the bank-side cache refreshes);
 *  - a manual balance edit on a connected wallet turns override on, so
 *    the next sync can never silently overwrite the user's number;
 *  - audit logs and push bodies never contain amounts or identifiers.
 */
class BankSyncService
{
    /** Balance types in preference order (available -> booked -> expected). */
    private const BALANCE_TYPE_ORDER = ['ITAV', 'CLAV', 'ITBD', 'XPCD'];

    /** Consent-expiry push thresholds, days before expiry. */
    private const EXPIRY_THRESHOLDS = [14, 3, 0];

    private const STATE_TTL_SECONDS = 600;

    public function __construct(
        private readonly EnableBankingClient $client,
        private readonly WalletProvisioningService $wallets,
        private readonly AuditLogService $audit,
        private readonly PushSender $pushSender,
        private readonly PushNotificationService $push,
    ) {}

    // ------------------------------------------------------------------
    // Status
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    public function status(User $user): array
    {
        $configured = $this->client->isConfigured();
        $connection = $user->household_id === null
            ? null
            : $this->connectionForHousehold((int) $user->household_id);
        $wallet = $connection?->wallet;

        // Top-level status is what the UI branches on; the connection
        // payload keeps the raw state (e.g. disconnected) underneath.
        $connectionStatus = $connection === null
            ? BankConnection::STATUS_NOT_CONNECTED
            : ($connection->isConsentExpired()
                ? BankConnection::STATUS_EXPIRED
                : $connection->status);
        $status = match (true) {
            ! $configured => 'not_configured',
            $connection === null,
            $connectionStatus === BankConnection::STATUS_NOT_CONNECTED,
            $connectionStatus === BankConnection::STATUS_DISCONNECTED => 'not_connected',
            default => $connectionStatus,
        };

        return [
            'configured' => $configured,
            'status' => $status,
            'provider' => BankConnection::PROVIDER_ENABLE_BANKING,
            'redirect_url' => (string) config('enable_banking.redirect_url'),
            'redirectUrl' => (string) config('enable_banking.redirect_url'),
            'frontend_url' => (string) config('enable_banking.frontend_url'),
            'consent_days' => $this->consentDays(),
            'setup_steps' => $configured ? [] : $this->setupSteps(),
            'connection' => $connection === null ? null : $this->connectionPayload($connection, $connectionStatus),
            'wallet' => $wallet === null ? null : $this->walletPayload($wallet),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function setupSteps(): array
    {
        $redirectUrl = (string) config('enable_banking.redirect_url');

        return [
            'Hozz létre Enable Banking alkalmazást (restricted production, saját számla), és regisztráld benne ezt az átirányítási címet: '.$redirectUrl,
            'Állítsd be a szerveren titokként: ENABLE_BANKING_APP_ID és ENABLE_BANKING_PRIVATE_KEY (a privát kulcs PEM formában, egysoros titokban \\n elválasztókkal is megadható).',
            'Opcionálisan: ENABLE_BANKING_REDIRECT_URL, ha nem az alapértelmezett frontend-callback cím kell.',
            'Ezután itt, a Beállításokban csatlakoztatható az MBH-számla; az engedély legfeljebb 180 napig érvényes, lejárat előtt emlékeztetőt küldünk.',
        ];
    }

    // ------------------------------------------------------------------
    // ASPSPs (MBH + predecessors only)
    // ------------------------------------------------------------------

    /**
     * Hungarian personal ASPSPs that belong to MBH Bank or one of its
     * predecessors (MKB, Takarékbank, Budapest Bank) — the account may
     * still be registered under the predecessor's name at Enable Banking.
     *
     * @return array<int, array{name: string, country: string, maximum_consent_validity: ?int}>
     */
    public function aspsps(): array
    {
        $this->assertConfigured();

        $filtered = [];
        foreach ($this->client->aspsps('HU', 'personal') as $aspsp) {
            $name = $aspsp['name'] ?? null;
            $country = strtoupper((string) ($aspsp['country'] ?? 'HU'));
            if (! is_string($name) || $name === '' || $country !== 'HU') {
                continue;
            }
            if (! $this->isMbhAspsp($name)) {
                continue;
            }

            $maxValidity = $aspsp['maximum_consent_validity'] ?? null;
            $filtered[] = [
                'name' => $name,
                'country' => $country,
                'maximum_consent_validity' => is_numeric($maxValidity)
                    ? (int) $maxValidity
                    : null,
            ];
        }

        return $filtered;
    }

    private function isMbhAspsp(string $name): bool
    {
        // Accent-insensitive, punctuation-insensitive matching so e.g.
        // "Takarékbank Zrt.", "MBH Bank" and "Budapest Bank" all match,
        // while unrelated banks do not.
        $normalized = Str::lower(Str::ascii($name));
        $normalized = preg_replace('/[^a-z0-9]+/', ' ', $normalized) ?? '';
        $normalized = ' '.trim(preg_replace('/\s+/', ' ', $normalized) ?? '').' ';

        foreach (['mbh', 'mkb', 'takarek', 'budapest bank'] as $needle) {
            if (str_contains($normalized, ' '.$needle.' ')
                || str_contains($normalized, ' '.$needle)) {
                return true;
            }
        }

        return false;
    }

    // ------------------------------------------------------------------
    // Consent flow
    // ------------------------------------------------------------------

    /**
     * Validate the chosen bank against the live MBH list, stash a
     * single-use state bound to household+user+bank+wallet for 10
     * minutes, and return the bank URL to redirect to.
     *
     * @return array{url: string, state: string, aspsp_name: string, aspsp_country: string, valid_until: string}
     */
    public function startAuth(User $user, string $aspspName, string $aspspCountry = 'HU', ?int $walletId = null): array
    {
        $this->assertConfigured();
        $household = $this->householdFor($user);
        $wallet = $this->resolveWallet($user, $household, $walletId);

        $aspsp = collect($this->aspsps())->first(
            fn (array $candidate) => $candidate['name'] === $aspspName
                && $candidate['country'] === strtoupper($aspspCountry),
        );
        if ($aspsp === null) {
            throw new EnableBankingException(
                'bank_aspsp_not_supported',
                'Ez a bank nem érhető el MBH-kapcsolatként. Válassz a listából.',
                422,
            );
        }

        $days = $this->consentDays();
        if (($aspsp['maximum_consent_validity'] ?? null) !== null) {
            // maximum_consent_validity is reported in seconds.
            $bankDays = intdiv((int) $aspsp['maximum_consent_validity'], 86400);
            if ($bankDays > 0) {
                $days = min($days, $bankDays);
            }
        }
        $validUntil = CarbonImmutable::now('UTC')->addDays(max(1, $days));

        $state = Str::random(64);
        Cache::put($this->stateKey($state), [
            'household_id' => $household->id,
            'user_id' => $user->id,
            'aspsp_name' => $aspsp['name'],
            'aspsp_country' => $aspsp['country'],
            'wallet_id' => $wallet->id,
        ], self::STATE_TTL_SECONDS);

        try {
            $url = $this->client->startAuth($aspsp['name'], $aspsp['country'], $state, $validUntil);
        } catch (EnableBankingException $e) {
            Cache::forget($this->stateKey($state));
            throw $e;
        }

        $this->audit->record('bank.auth_started', $user->id, $household->id, 'bank_connection', null, [
            'aspsp_name' => $aspsp['name'],
            'aspsp_country' => $aspsp['country'],
        ]);

        return [
            'url' => $url,
            'state' => $state,
            'aspsp_name' => $aspsp['name'],
            'aspsp_country' => $aspsp['country'],
            'valid_until' => $validUntil->toIso8601String(),
        ];
    }

    /**
     * Exchange the callback code, persist the session (identifiers
     * encrypted), pick the account and run the first balance sync.
     * A failing first sync does not undo the connection: the status
     * payload carries sync_error and the user can retry with /bank/sync.
     *
     * @return array<string, mixed> status payload + sync_error
     */
    public function handleCallback(User $user, string $code, string $state): array
    {
        $this->assertConfigured();
        $household = $this->householdFor($user);

        // Single-use: pull first, so a replayed state can never match.
        $pending = Cache::pull($this->stateKey($state));
        if (! is_array($pending)
            || (int) ($pending['household_id'] ?? 0) !== $household->id
            || (int) ($pending['user_id'] ?? 0) !== $user->id) {
            throw new EnableBankingException(
                'bank_invalid_state',
                'A banki kapcsolódás lejárt vagy érvénytelen. Indítsd újra a kapcsolódást.',
                422,
            );
        }

        // Resolve the wallet before exchanging the code: the code is
        // single-use upstream, so local validation must not burn it.
        $wallet = $this->resolveWallet($user, $household, isset($pending['wallet_id']) ? (int) $pending['wallet_id'] : null);

        $session = $this->client->createSession($code);
        $accountUid = $this->pickAccountUid($session['accounts']);
        if ($accountUid === null) {
            throw new EnableBankingException(
                'bank_no_account',
                'A bank nem adott hozzáférhető számlát ehhez az engedélyhez.',
                422,
            );
        }
        $validUntil = $this->parseDate($session['valid_until'])
            ?? CarbonImmutable::now('UTC')->addDays($this->consentDays());

        $existing = $this->connectionForHousehold($household->id);
        $previousSessionId = $existing?->session_id;

        $connection = DB::transaction(function () use ($household, $wallet, $pending, $session, $accountUid, $validUntil, $existing) {
            $connection = $existing ?? new BankConnection([
                'household_id' => $household->id,
                'provider' => BankConnection::PROVIDER_ENABLE_BANKING,
            ]);

            $connection->forceFill([
                'wallet_id' => $wallet->id,
                'aspsp_name' => (string) $pending['aspsp_name'],
                'aspsp_country' => (string) $pending['aspsp_country'],
                'session_id' => $session['session_id'],
                'account_uid' => $accountUid,
                'consent_valid_until' => $validUntil,
                'status' => BankConnection::STATUS_CONNECTED,
                'last_error_code' => null,
                // New consent = new expiry: reminders start over.
                'expiry_reminded_for' => null,
                'expiry_reminder_threshold' => null,
            ])->save();

            return $connection;
        });

        // Reconnect replaced the session: revoke the old one best-effort.
        if (is_string($previousSessionId) && $previousSessionId !== ''
            && $previousSessionId !== $session['session_id']) {
            try {
                $this->client->deleteSession($previousSessionId);
            } catch (EnableBankingException $e) {
                Log::warning('bank.old_session_revoke_failed', ['code' => $e->errorCode]);
            }
        }

        $this->audit->record('bank.connected', $user->id, $household->id, 'bank_connection', $connection->id, [
            'aspsp_name' => $connection->aspsp_name,
            'aspsp_country' => $connection->aspsp_country,
            'wallet_id' => $wallet->id,
        ]);

        $syncError = null;
        try {
            $this->syncConnection($connection->fresh(), $user);
        } catch (EnableBankingException $e) {
            $syncError = $e->errorCode;
        }

        return array_merge($this->status($user), ['sync_error' => $syncError]);
    }

    // ------------------------------------------------------------------
    // Sync
    // ------------------------------------------------------------------

    /**
     * Manual sync for the caller's household.
     *
     * @return array<string, mixed> status payload
     */
    public function sync(User $user): array
    {
        $this->assertConfigured();
        $household = $this->householdFor($user);
        $connection = $this->requireConnection($household->id);

        $this->syncConnection($connection, $user);

        return $this->status($user);
    }

    /**
     * Read the balance and apply it. Throws EnableBankingException on
     * failure after recording status/last_error_code on the connection.
     */
    public function syncConnection(BankConnection $connection, ?User $actor = null): void
    {
        if (! $connection->isActive() || $connection->account_uid === null) {
            throw new EnableBankingException(
                'bank_not_connected',
                'Nincs csatlakoztatott bankszámla.',
                409,
            );
        }

        if ($connection->isConsentExpired()) {
            $connection->forceFill([
                'status' => BankConnection::STATUS_EXPIRED,
                'last_error_code' => 'bank_consent_expired',
            ])->save();

            throw new EnableBankingException(
                'bank_consent_expired',
                'A banki engedély lejárt. Csatlakoztasd újra a számlát.',
                409,
            );
        }

        try {
            $balance = $this->pickBalance($this->client->balances((string) $connection->account_uid));
        } catch (EnableBankingException $e) {
            $connection->forceFill([
                'status' => BankConnection::STATUS_ERROR,
                'last_error_code' => $e->errorCode,
            ])->save();
            $this->audit->record('bank.sync_failed', $actor?->id, $connection->household_id, 'bank_connection', $connection->id, [
                'code' => $e->errorCode,
            ]);

            throw $e;
        }

        $now = CarbonImmutable::now('UTC');

        DB::transaction(function () use ($connection, $balance, $now) {
            $wallet = $this->walletForConnection($connection);

            $connection->forceFill([
                'wallet_id' => $wallet->id,
                'account_currency' => $balance['currency'],
                'last_balance_amount' => $balance['amount'],
                'balance_type' => $balance['type'],
                'balance_reference_date' => $balance['reference_date'],
                'last_synced_at' => $now,
                'status' => BankConnection::STATUS_CONNECTED,
                'last_error_code' => null,
            ])->save();

            $wallet->bank_balance = $balance['amount'];
            $wallet->bank_balance_synced_at = $now;
            $wallet->manual_override = (bool) $connection->manual_override;
            if (! $connection->manual_override) {
                // Effective balance follows the bank.
                $wallet->manual_balance = $balance['amount'];
                $wallet->balance_source = 'bank';
            } else {
                // User pinned a manual number: keep it effective.
                $wallet->balance_source = 'manual';
            }
            $wallet->save();
        });

        $this->audit->record('bank.synced', $actor?->id, $connection->household_id, 'bank_connection', $connection->id, [
            'aspsp_name' => $connection->aspsp_name,
            'manual_override' => (bool) $connection->manual_override,
            'balance_type' => $balance['type'],
        ]);
    }

    /**
     * Choose the HUF balance: type preference ITAV > CLAV > ITBD > XPCD >
     * anything else, newest reference_date within the same rank.
     * A non-HUF-only account is an error rather than a silently wrong
     * forint figure.
     *
     * @param  array<int, array<string, mixed>>  $balances
     * @return array{amount: float, currency: string, type: ?string, reference_date: ?string}
     */
    public function pickBalance(array $balances): array
    {
        $candidates = [];
        foreach ($balances as $entry) {
            $amount = $entry['balance_amount']['amount'] ?? null;
            $currency = strtoupper((string) ($entry['balance_amount']['currency'] ?? ''));
            if (! is_numeric($amount) || $currency === '') {
                continue;
            }
            $type = strtoupper((string) ($entry['balance_type'] ?? ''));
            $rank = array_search($type, self::BALANCE_TYPE_ORDER, true);
            $candidates[] = [
                'amount' => round((float) $amount, 2),
                'currency' => $currency,
                'type' => $type !== '' ? $type : null,
                'reference_date' => $this->parseDateString($entry['reference_date'] ?? null),
                'rank' => $rank === false ? count(self::BALANCE_TYPE_ORDER) : $rank,
            ];
        }

        $huf = array_values(array_filter(
            $candidates,
            fn (array $candidate) => $candidate['currency'] === 'HUF',
        ));

        if ($huf === []) {
            throw new EnableBankingException(
                'bank_no_huf_balance',
                'A csatlakoztatott számlán nem található forint egyenleg.',
                422,
            );
        }

        usort($huf, function (array $a, array $b) {
            if ($a['rank'] !== $b['rank']) {
                return $a['rank'] <=> $b['rank'];
            }

            return strcmp((string) ($b['reference_date'] ?? ''), (string) ($a['reference_date'] ?? ''));
        });

        $chosen = $huf[0];
        unset($chosen['rank']);

        return $chosen;
    }

    // ------------------------------------------------------------------
    // Manual override
    // ------------------------------------------------------------------

    /**
     * Toggle the override. Turning it off immediately applies the last
     * known bank balance as the effective balance (a fresh sync can
     * follow via /bank/sync). Turning it on keeps the current effective
     * balance pinned.
     *
     * @return array<string, mixed> status payload
     */
    public function setManualOverride(User $user, bool $enabled): array
    {
        $household = $this->householdFor($user);
        $connection = $this->requireConnection($household->id);

        DB::transaction(function () use ($connection, $enabled) {
            $wallet = $this->walletForConnection($connection);

            $connection->forceFill(['manual_override' => $enabled])->save();

            $wallet->manual_override = $enabled;
            if (! $enabled && $connection->last_balance_amount !== null) {
                $wallet->manual_balance = (float) $connection->last_balance_amount;
                $wallet->bank_balance = (float) $connection->last_balance_amount;
                $wallet->bank_balance_synced_at = $connection->last_synced_at;
                $wallet->balance_source = 'bank';
            } elseif ($enabled) {
                $wallet->balance_source = 'manual';
            }
            $wallet->save();
        });

        $this->audit->record('bank.manual_override_changed', $user->id, $household->id, 'bank_connection', $connection->id, [
            'enabled' => $enabled,
        ]);

        return $this->status($user);
    }

    /**
     * Called from the manual-balance edit endpoints: editing the balance
     * of a bank-connected wallet pins it, so the next sync refreshes the
     * bank cache without overwriting the user's figure. No-op when the
     * wallet has no active connection.
     */
    public function markManualEdit(Wallet $wallet): void
    {
        $connection = BankConnection::query()
            ->where('household_id', $wallet->household_id)
            ->where('provider', BankConnection::PROVIDER_ENABLE_BANKING)
            ->where('wallet_id', $wallet->id)
            ->first();

        if ($connection === null || ! $connection->isActive()) {
            return;
        }

        DB::transaction(function () use ($connection, $wallet) {
            $connection->forceFill(['manual_override' => true])->save();
            $wallet->forceFill([
                'manual_override' => true,
                'balance_source' => 'manual',
            ])->save();
        });
    }

    // ------------------------------------------------------------------
    // Disconnect
    // ------------------------------------------------------------------

    /**
     * Revoke the bank session best-effort, then forget the identifiers
     * locally. The effective balance stays as-is and becomes manual.
     *
     * @return array<string, mixed> status payload
     */
    public function disconnect(User $user): array
    {
        $household = $this->householdFor($user);
        $connection = $this->connectionForHousehold($household->id);

        if ($connection !== null && $connection->status !== BankConnection::STATUS_DISCONNECTED) {
            if (is_string($connection->session_id) && $connection->session_id !== ''
                && $this->client->isConfigured()) {
                try {
                    $this->client->deleteSession($connection->session_id);
                } catch (EnableBankingException $e) {
                    // Local disconnect proceeds regardless; the consent
                    // also dies on its own at consent_valid_until.
                    Log::warning('bank.disconnect_revoke_failed', ['code' => $e->errorCode]);
                }
            }

            DB::transaction(function () use ($connection) {
                $wallet = $connection->wallet;
                $connection->forceFill([
                    'session_id' => null,
                    'account_uid' => null,
                    'consent_valid_until' => null,
                    'manual_override' => false,
                    'status' => BankConnection::STATUS_DISCONNECTED,
                    'last_error_code' => null,
                    'expiry_reminded_for' => null,
                    'expiry_reminder_threshold' => null,
                ])->save();

                if ($wallet !== null) {
                    $wallet->forceFill([
                        'manual_override' => false,
                        'balance_source' => 'manual',
                    ])->save();
                }
            });

            $this->audit->record('bank.disconnected', $user->id, $household->id, 'bank_connection', $connection->id, [
                'aspsp_name' => $connection->aspsp_name,
            ]);
        }

        return $this->status($user);
    }

    // ------------------------------------------------------------------
    // Cron: daily sync + consent-expiry reminders
    // ------------------------------------------------------------------

    /**
     * Sync every active connection at most once per Budapest calendar
     * day (the endpoint is meant to be called daily; the guard makes an
     * hourly scheduler harmless too) and send consent-expiry pushes at
     * 14 / 3 / 0 days left, deduped per expiry date + threshold.
     *
     * @return array<string, mixed> counters only — no amounts, no ids
     */
    public function runCron(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');
        $stats = [
            'status' => 'ok',
            'checked' => 0,
            'synced' => 0,
            'failed' => 0,
            'skipped' => 0,
            'expired' => 0,
            'reminders_sent' => 0,
            'push_sent' => 0,
        ];

        if (! $this->client->isConfigured()) {
            $stats['status'] = 'not_configured';

            return $stats;
        }

        $connections = BankConnection::query()
            ->where('provider', BankConnection::PROVIDER_ENABLE_BANKING)
            ->whereIn('status', [
                BankConnection::STATUS_CONNECTED,
                BankConnection::STATUS_ERROR,
                BankConnection::STATUS_EXPIRED,
            ])
            ->whereNotNull('session_id')
            ->whereNotNull('account_uid')
            ->orderBy('id')
            ->get();

        foreach ($connections as $connection) {
            $stats['checked']++;

            $reminder = $this->maybeSendExpiryReminder($connection, $now);
            $stats['reminders_sent'] += $reminder['reminded'] ? 1 : 0;
            $stats['push_sent'] += $reminder['push_sent'];

            if ($connection->isConsentExpired()) {
                $stats['expired']++;
                if ($connection->status !== BankConnection::STATUS_EXPIRED) {
                    $connection->forceFill([
                        'status' => BankConnection::STATUS_EXPIRED,
                        'last_error_code' => 'bank_consent_expired',
                    ])->save();
                }

                continue;
            }

            if ($this->syncedToday($connection, $now)) {
                $stats['skipped']++;

                continue;
            }

            try {
                $this->syncConnection($connection);
                $stats['synced']++;
            } catch (EnableBankingException) {
                $stats['failed']++;
            } catch (\Throwable $e) {
                Log::warning('bank.cron_sync_failed', [
                    'household_id' => $connection->household_id,
                    'exception' => $e::class,
                ]);
                $stats['failed']++;
            }
        }

        return $stats;
    }

    private function syncedToday(BankConnection $connection, CarbonImmutable $now): bool
    {
        if ($connection->last_synced_at === null
            || $connection->status !== BankConnection::STATUS_CONNECTED) {
            return false;
        }

        $timezone = (string) config('push_notifications.timezone', 'Europe/Budapest');

        return $connection->last_synced_at->copy()->setTimezone($timezone)->toDateString()
            === $now->setTimezone($timezone)->toDateString();
    }

    /**
     * @return array{reminded: bool, push_sent: int}
     */
    private function maybeSendExpiryReminder(BankConnection $connection, CarbonImmutable $now): array
    {
        $none = ['reminded' => false, 'push_sent' => 0];

        if ($connection->consent_valid_until === null) {
            return $none;
        }

        $timezone = (string) config('push_notifications.timezone', 'Europe/Budapest');
        $today = $now->setTimezone($timezone)->startOfDay();
        $expiryDate = CarbonImmutable::instance($connection->consent_valid_until)
            ->setTimezone($timezone)->startOfDay();
        $daysLeft = (int) $today->diffInDays($expiryDate, false);

        if ($daysLeft < 0) {
            return $none;
        }

        // The tightest threshold that already covers the remaining days:
        // 10 days left -> the 14-day reminder is due; 2 -> the 3-day one.
        $threshold = null;
        foreach (self::EXPIRY_THRESHOLDS as $candidate) {
            if ($daysLeft <= $candidate) {
                $threshold = $candidate;
            }
        }
        if ($threshold === null) {
            return $none;
        }

        $alreadyReminded = $connection->expiry_reminded_for !== null
            && $connection->expiry_reminded_for->toDateString() === $expiryDate->toDateString()
            && $connection->expiry_reminder_threshold !== null
            && $connection->expiry_reminder_threshold <= $threshold;
        if ($alreadyReminded) {
            return $none;
        }

        $pushSent = $this->sendExpiryPush($connection, $daysLeft, $threshold, $expiryDate);

        // Only dedupe once somebody actually got it: if push is off for
        // everyone today, tomorrow's run may still reach them inside
        // the same threshold window.
        if ($pushSent === 0) {
            return $none;
        }

        $connection->forceFill([
            'expiry_reminded_for' => $expiryDate->toDateString(),
            'expiry_reminder_threshold' => $threshold,
        ])->save();

        $this->audit->record('bank.consent_expiry_reminded', null, $connection->household_id, 'bank_connection', $connection->id, [
            'days_left' => $daysLeft,
            'threshold' => $threshold,
        ]);

        return ['reminded' => true, 'push_sent' => $pushSent];
    }

    private function sendExpiryPush(
        BankConnection $connection,
        int $daysLeft,
        int $threshold,
        CarbonImmutable $expiryDate,
    ): int {
        if (! $this->push->isConfigured()) {
            return 0;
        }

        $body = $daysLeft === 0
            ? 'Az MBH banki kapcsolat engedélye ma lejár. Újítsd meg a Beállításokban, hogy az egyenleg tovább szinkronizáljon.'
            : 'Az MBH banki kapcsolat engedélye '.$daysLeft.' nap múlva lejár. Újítsd meg a Beállításokban, hogy az egyenleg tovább szinkronizáljon.';

        $payload = new PushPayload(
            title: 'Összhang – banki kapcsolat lejár',
            body: $body,
            url: (string) config('enable_banking.settings_path', '/settings'),
            tag: 'osszhang-bank-consent-'.$threshold.'-'.$expiryDate->toDateString(),
            data: [
                'type' => 'bank_consent_expiry',
                'days_left' => $daysLeft,
            ],
        );

        $sent = 0;
        $users = User::query()
            ->where('household_id', $connection->household_id)
            ->where('is_active', true)
            ->get();

        foreach ($users as $user) {
            if (! ($this->push->preferencesFor($user)['enabled'] ?? false)) {
                continue;
            }
            if ($user->pushSubscriptions()->count() === 0) {
                continue;
            }
            try {
                $sent += $this->pushSender->send($user, $payload)->sent;
            } catch (\Throwable $e) {
                Log::warning('bank.expiry_push_failed', [
                    'user_id' => $user->id,
                    'exception' => $e::class,
                ]);
            }
        }

        return $sent;
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function assertConfigured(): void
    {
        if (! $this->client->isConfigured()) {
            throw EnableBankingException::notConfigured();
        }
    }

    private function householdFor(User $user): Household
    {
        $household = $user->household;
        if (! $household instanceof Household) {
            throw new EnableBankingException(
                'bank_no_household',
                'Ehhez a fiókhoz nincs háztartás rendelve.',
                422,
            );
        }

        return $household;
    }

    private function connectionForHousehold(int $householdId): ?BankConnection
    {
        return BankConnection::query()
            ->forHousehold($householdId)
            ->where('provider', BankConnection::PROVIDER_ENABLE_BANKING)
            ->first();
    }

    private function requireConnection(int $householdId): BankConnection
    {
        $connection = $this->connectionForHousehold($householdId);
        if ($connection === null || ! $connection->isActive()) {
            throw new EnableBankingException(
                'bank_not_connected',
                'Nincs csatlakoztatott bankszámla.',
                409,
            );
        }

        return $connection;
    }

    private function resolveWallet(User $user, Household $household, ?int $walletId): Wallet
    {
        if ($walletId === null) {
            return $this->wallets->ensureSharedWallet($household);
        }

        // Household-scoped and access-checked: another household's (or a
        // sibling's private) wallet id must never become the bank wallet.
        $wallet = Wallet::query()
            ->accessibleTo($user)
            ->where('household_id', $household->id)
            ->find($walletId);

        if ($wallet === null) {
            throw new EnableBankingException(
                'bank_wallet_not_found',
                'A kiválasztott kassza nem található.',
                422,
            );
        }

        return $wallet;
    }

    private function walletForConnection(BankConnection $connection): Wallet
    {
        $wallet = $connection->wallet;
        if ($wallet !== null && $wallet->household_id === $connection->household_id) {
            return $wallet;
        }

        // Wallet was deleted (FK nulls it) or drifted: fall back to the
        // household's shared wallet so sync keeps working.
        $household = $connection->household;
        if (! $household instanceof Household) {
            throw new EnableBankingException(
                'bank_no_household',
                'A banki kapcsolathoz tartozó háztartás nem található.',
                409,
            );
        }

        return $this->wallets->ensureSharedWallet($household);
    }

    /**
     * Accounts arrive either as uid strings or as objects carrying uid
     * (and sometimes a currency hint). Prefer a HUF hint, else first.
     *
     * @param  array<int, mixed>  $accounts
     */
    private function pickAccountUid(array $accounts): ?string
    {
        $first = null;
        foreach ($accounts as $account) {
            $uid = null;
            $currency = null;
            if (is_string($account) && $account !== '') {
                $uid = $account;
            } elseif (is_array($account)) {
                $candidate = $account['uid'] ?? $account['account_uid'] ?? $account['id'] ?? null;
                $uid = is_string($candidate) && $candidate !== '' ? $candidate : null;
                $currency = strtoupper((string) ($account['currency'] ?? $account['account_currency'] ?? ''));
            }

            if ($uid === null) {
                continue;
            }
            if ($currency === 'HUF') {
                return $uid;
            }
            $first ??= $uid;
        }

        return $first;
    }

    private function consentDays(): int
    {
        return max(1, min(180, (int) config('enable_banking.consent_days', 180)));
    }

    private function stateKey(string $state): string
    {
        return 'bank:auth-state:'.hash('sha256', $state);
    }

    private function parseDate(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->setTimezone('UTC');
        } catch (\Throwable) {
            return null;
        }
    }

    private function parseDateString(mixed $value): ?string
    {
        return $this->parseDate($value)?->toDateString();
    }

    /**
     * @return array<string, mixed>
     */
    private function connectionPayload(BankConnection $connection, string $status): array
    {
        $wallet = $connection->wallet;

        return [
            'id' => $connection->id,
            'provider' => $connection->provider,
            'status' => $status,
            'aspsp_name' => $connection->aspsp_name,
            'aspspName' => $connection->aspsp_name,
            'aspsp_country' => $connection->aspsp_country,
            'wallet_id' => $connection->wallet_id,
            'walletId' => $connection->wallet_id,
            'account_currency' => $connection->account_currency,
            'consent_valid_until' => $connection->consent_valid_until?->toIso8601String(),
            'consentValidUntil' => $connection->consent_valid_until?->toIso8601String(),
            'last_synced_at' => $connection->last_synced_at?->toIso8601String(),
            'lastSyncedAt' => $connection->last_synced_at?->toIso8601String(),
            'last_balance_amount' => $connection->last_balance_amount !== null
                ? (float) $connection->last_balance_amount
                : null,
            'lastBalanceAmount' => $connection->last_balance_amount !== null
                ? (float) $connection->last_balance_amount
                : null,
            'balance_type' => $connection->balance_type,
            'balance_reference_date' => $connection->balance_reference_date?->toDateString(),
            'manual_override' => (bool) $connection->manual_override,
            'manualOverride' => (bool) $connection->manual_override,
            'balance_source' => $wallet?->balance_source ?? 'manual',
            'balanceSource' => $wallet?->balance_source ?? 'manual',
            'effective_balance' => $wallet !== null ? (float) $wallet->manual_balance : null,
            'effectiveBalance' => $wallet !== null ? (float) $wallet->manual_balance : null,
            'last_error_code' => $connection->last_error_code,
            'lastErrorCode' => $connection->last_error_code,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function walletPayload(Wallet $wallet): array
    {
        return [
            'id' => $wallet->id,
            'name' => $wallet->name,
            'manual_balance' => (float) ($wallet->manual_balance ?? 0),
            'manualBalance' => (float) ($wallet->manual_balance ?? 0),
            'bank_balance' => $wallet->bank_balance !== null ? (float) $wallet->bank_balance : null,
            'bankBalance' => $wallet->bank_balance !== null ? (float) $wallet->bank_balance : null,
            'bank_balance_synced_at' => $wallet->bank_balance_synced_at?->toIso8601String(),
            'balance_source' => $wallet->balance_source ?? 'manual',
            'balanceSource' => $wallet->balance_source ?? 'manual',
            'manual_override' => (bool) ($wallet->manual_override ?? false),
            'manualOverride' => (bool) ($wallet->manual_override ?? false),
        ];
    }
}
