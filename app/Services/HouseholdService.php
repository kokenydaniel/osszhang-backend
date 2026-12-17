<?php

namespace App\Services;

use App\Http\Requests\Household\AddMemberRequest;
use App\Http\Requests\Household\DestroyHouseholdRequest;
use App\Http\Requests\Household\UpdateHouseholdRequest;
use App\Http\Requests\Household\UpdateInviteCodeRequest;
use App\Http\Requests\Household\UpdateMemberRequest;
use App\Http\Resources\UserResource;
use App\Models\Household;
use App\Models\User;
use App\Services\Bank\BankSyncService;
use App\Support\AccessControl;
use App\Support\HouseholdRole;
use App\Support\IntegrationUrlGuard;
use App\Support\PlatformModules;
use App\Support\BudgetSettings;
use App\Support\BusinessSettings;
use App\Support\DashboardSettings;
use App\Support\DebtsSettings;
use App\Support\MetersSettings;
use App\Support\InsuranceSettings;
use App\Support\RentalSettings;
use App\Support\PocketMoneySettings;
use App\Support\SavingsSettings;
use App\Support\UtilitiesSettings;
use App\Support\UtilitySplitParticipants;
use App\Support\UtilityTemplates;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class HouseholdService
{
    public function __construct(
        private readonly EncryptedRecordService $crypto,
        private readonly BankSyncService $bankSync,
        private readonly AuditLogService $audit,
    ) {}

    public function show(Household $household): Household
    {
        return $household->load('users');
    }

    public function update(Household $household, UpdateHouseholdRequest $request, User $user): Household
    {
        $this->assertTierAllowsModuleSettings($user, $request);

        if ($request->has('utility_split_partner_id') && $request->utility_split_partner_id !== null) {
            $partner = User::find($request->utility_split_partner_id);
            if (! $partner || $partner->household_id !== $household->id) {
                throw new HttpResponseException(response()->json([
                    'message' => 'A kiválasztott tag nem része ennek a háztartásnak.',
                ], 422));
            }
        }

        // Multi-participant default list: validated here (members,
        // unique, percents summing to exactly 100). An empty list or
        // null clears the stored list, back to the derived default.
        $incomingSettings = is_array($request->utilities_settings) ? $request->utilities_settings : [];
        $participantsSent = array_key_exists('split_participants', $incomingSettings);
        $incomingParticipants = null;
        if ($participantsSent) {
            $rawParticipants = $incomingSettings['split_participants'];
            if ($rawParticipants === null || $rawParticipants === []) {
                $incomingParticipants = [];
            } else {
                $memberIds = User::query()
                    ->where('household_id', $household->id)
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
                $partialIds = User::query()
                    ->where('household_id', $household->id)
                    ->where('role', HouseholdRole::PARTIAL)
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
                $validated = UtilitySplitParticipants::validate(
                    $rawParticipants,
                    $memberIds,
                    2,
                    'user_id',
                    $partialIds,
                );
                if ($validated['error'] !== null) {
                    throw new HttpResponseException(response()->json([
                        'message' => $validated['error'],
                        'errors' => ['utilities_settings.split_participants' => [$validated['error']]],
                    ], 422));
                }
                $incomingParticipants = $validated['participants'];
            }
        }
        $storedSettings = UtilitiesSettings::resolve($household->utilities_settings);
        $storedParticipants = $storedSettings['split_participants'];
        $effectiveParticipants = $participantsSent ? $incomingParticipants : $storedParticipants;

        // Turning the split on in this request needs a valid partner
        // (sent now or already stored) or a participant list of at
        // least two. Unrelated updates stay allowed for legacy
        // households that are enabled without a partner.
        if ($request->has('utility_split_enabled') && $request->boolean('utility_split_enabled')) {
            $partnerId = $request->has('utility_split_partner_id')
                ? $request->utility_split_partner_id
                : $household->utility_split_partner_id;
            $partner = $partnerId !== null
                ? User::query()->where('household_id', $household->id)->find($partnerId)
                : null;
            if ($partner === null && count($effectiveParticipants) < 2) {
                throw new HttpResponseException(response()->json([
                    'message' => 'A rezsi megosztáshoz válassz egy háztartási tagot partnernek.',
                    'errors' => ['utility_split_partner_id' => ['A rezsi megosztáshoz partner szükséges.']],
                ], 422));
            }
        }

        $defaultPayerId = is_array($request->utilities_settings)
            ? ($request->utilities_settings['default_payer_user_id'] ?? null)
            : null;
        if ($defaultPayerId !== null
            && ! User::query()->where('household_id', $household->id)->whereKey((int) $defaultPayerId)->exists()) {
            throw new HttpResponseException(response()->json([
                'message' => 'Az alapértelmezett fizető nem része ennek a háztartásnak.',
                'errors' => ['utilities_settings.default_payer_user_id' => ['Az alapértelmezett fizető nem része ennek a háztartásnak.']],
            ], 422));
        }

        $data = [];
        $householdSensitive = null;

        if ($request->has('name')) {
            $data['name'] = $request->name;
        }
        if ($request->has('manual_balance')) {
            $sharedWallet = app(WalletProvisioningService::class)
                ->sharedWalletForHousehold($household);
            $sharedWallet->update(['manual_balance' => (float) $request->manual_balance]);
            // Same pin as the wallet endpoint: a manual edit on a
            // bank-connected wallet turns the override on.
            $this->bankSync->markManualEdit($sharedWallet->fresh());
        }
        foreach (['budget', 'savings', 'debts', 'utilities', 'meters', 'business', 'pocket_money', 'insurance', 'rental', 'receivables'] as $module) {
            $key = "{$module}_enabled";
            if ($request->has($key)) {
                $data[$key] = $request->boolean($key);
            }
        }
        if ($request->has('onboarding_completed')) {
            $data['onboarding_completed'] = $request->boolean('onboarding_completed');
        }
        if ($request->has('business_name')) {
            $data['business_name'] = $request->business_name;
        }
        if ($request->has('shopify_import_enabled')) {
            $data['shopify_import_enabled'] = $request->boolean('shopify_import_enabled');
        }
        if ($request->has('shopify_shop_url')) {
            // Store only the bare *.myshopify.com host (validated in the
            // form request; the client re-checks before every call).
            $data['shopify_shop_url'] = $request->shopify_shop_url
                ? IntegrationUrlGuard::normalizeShopifyHost((string) $request->shopify_shop_url)
                : null;
        }
        if ($request->has('woocommerce_import_enabled')) {
            $data['woocommerce_import_enabled'] = $request->boolean('woocommerce_import_enabled');
        }
        if ($request->has('woocommerce_shop_url')) {
            $data['woocommerce_shop_url'] = $request->woocommerce_shop_url;
        }
        if ($request->filled('woocommerce_consumer_key')) {
            $data['woocommerce_consumer_key'] = trim($request->woocommerce_consumer_key);
        }
        if ($request->filled('woocommerce_consumer_secret')) {
            $data['woocommerce_consumer_secret'] = trim($request->woocommerce_consumer_secret);
        }
        if ($request->has('unas_import_enabled')) {
            $data['unas_import_enabled'] = $request->boolean('unas_import_enabled');
        }
        if ($request->has('unas_shop_id')) {
            $data['unas_shop_id'] = $request->unas_shop_id;
        }
        if ($request->filled('unas_api_key')) {
            $data['unas_api_key'] = trim($request->unas_api_key);
        }
        if ($request->has('sumup_import_enabled')) {
            $data['sumup_import_enabled'] = $request->boolean('sumup_import_enabled');
        }
        if ($request->has('sumup_merchant_code')) {
            $data['sumup_merchant_code'] = $request->sumup_merchant_code ? trim($request->sumup_merchant_code) : null;
        }
        if ($request->filled('sumup_api_key')) {
            $data['sumup_api_key'] = trim($request->sumup_api_key);
        }
        if ($request->has('utility_split_enabled')) {
            $data['utility_split_enabled'] = $request->boolean('utility_split_enabled');
        }
        if ($request->has('utility_split_partner_id')) {
            $data['utility_split_partner_id'] = $request->utility_split_partner_id;
        }
        if ($request->has('budget_settings')) {
            $data['budget_settings'] = BudgetSettings::resolve($request->budget_settings);
        }
        // Keep the legacy partner fields in sync with the participant
        // list. The partner is always a standalone person participant
        // (never a group member): the partial-role participant if
        // there is one, otherwise the chosen/stored partner when still
        // standalone, otherwise — with a group on the list — the only
        // standalone person, and for person-only lists the second
        // participant as before. An all-group list has no partner
        // person. partner_share_percent mirrors that partner's
        // percent.
        $syncPartnerFor = function (array $participants) use ($household, $request): ?int {
            $standaloneIds = UtilitySplitParticipants::standaloneIds($participants);
            if ($standaloneIds === []) {
                return null;
            }
            $partial = User::query()
                ->where('household_id', $household->id)
                ->whereIn('id', $standaloneIds)
                ->where('role', HouseholdRole::PARTIAL)
                ->orderBy('id')
                ->first();
            if ($partial !== null) {
                return (int) $partial->id;
            }
            $sentPartnerId = $request->has('utility_split_partner_id') && $request->utility_split_partner_id !== null
                ? (int) $request->utility_split_partner_id
                : null;
            if ($sentPartnerId !== null && in_array($sentPartnerId, $standaloneIds, true)) {
                return $sentPartnerId;
            }
            $storedPartnerId = $household->utility_split_partner_id !== null
                ? (int) $household->utility_split_partner_id
                : null;
            if ($storedPartnerId !== null && in_array($storedPartnerId, $standaloneIds, true)) {
                return $storedPartnerId;
            }
            if (UtilitySplitParticipants::hasGroup($participants) && count($standaloneIds) === 1) {
                return $standaloneIds[0];
            }

            return $standaloneIds[1] ?? $standaloneIds[0];
        };

        $settingsOverrides = [];
        if ($participantsSent && $incomingParticipants !== []) {
            $syncPartnerId = $syncPartnerFor($incomingParticipants);
            $data['utility_split_partner_id'] = $syncPartnerId;
            $settingsOverrides['split_participants'] = $incomingParticipants;
            // All-group lists have no partner person: keep the stored
            // legacy ratio untouched instead of nulling it.
            $syncPercent = UtilitySplitParticipants::percentFor(
                $incomingParticipants,
                $syncPartnerId,
            );
            if ($syncPercent !== null) {
                $settingsOverrides['partner_share_percent'] = $syncPercent;
            }
        } elseif (! $participantsSent && $storedParticipants !== []) {
            $sentPartnerId = $request->has('utility_split_partner_id') && $request->utility_split_partner_id !== null
                ? (int) $request->utility_split_partner_id
                : null;
            $enabling = $request->has('utility_split_enabled') && $request->boolean('utility_split_enabled');
            if ($sentPartnerId !== null
                && UtilitySplitParticipants::containsMember($storedParticipants, $sentPartnerId)
                && ! UtilitySplitParticipants::contains($storedParticipants, $sentPartnerId)) {
                // The partner must stay a standalone participant; a
                // group member cannot be picked as partner.
                throw new HttpResponseException(response()->json([
                    'message' => 'Csoport tagja nem lehet a rezsi elszámolás partnere, csak saját résztvevő.',
                    'errors' => ['utility_split_partner_id' => ['Csoport tagja nem lehet a rezsi elszámolás partnere, csak saját résztvevő.']],
                ], 422));
            }
            if ($sentPartnerId !== null) {
                // A newly chosen partner joins the participant list
                // (with the partner percent) when not on it yet.
                $participants = UtilitySplitParticipants::appendWithPercent(
                    $storedParticipants,
                    $sentPartnerId,
                    $incomingSettings['partner_share_percent'] ?? $storedSettings['partner_share_percent'],
                );
                $settingsOverrides['split_participants'] = $participants;
                $settingsOverrides['partner_share_percent'] = UtilitySplitParticipants::percentFor(
                    $participants,
                    $sentPartnerId,
                );
            } elseif ($enabling
                && ! UtilitySplitParticipants::contains(
                    $storedParticipants,
                    $household->utility_split_partner_id !== null
                        ? (int) $household->utility_split_partner_id
                        : null,
                )) {
                $syncPartnerId = $syncPartnerFor($storedParticipants);
                $data['utility_split_partner_id'] = $syncPartnerId;
                $syncPercent = UtilitySplitParticipants::percentFor(
                    $storedParticipants,
                    $syncPartnerId,
                );
                if ($syncPercent !== null) {
                    $settingsOverrides['partner_share_percent'] = $syncPercent;
                }
            } elseif (array_key_exists('partner_share_percent', $incomingSettings)
                && is_numeric($incomingSettings['partner_share_percent'])) {
                // Legacy ratio edit: move the partner's percent in the
                // list and scale the other participants to match.
                $partnerId = $household->utility_split_partner_id !== null
                    ? (int) $household->utility_split_partner_id
                    : null;
                if (UtilitySplitParticipants::contains($storedParticipants, $partnerId)) {
                    $settingsOverrides['split_participants'] = UtilitySplitParticipants::withParticipantPercent(
                        $storedParticipants,
                        $partnerId,
                        (float) $incomingSettings['partner_share_percent'],
                    );
                }
            }
        }

        if ($request->has('utilities_settings') || $settingsOverrides !== []) {
            // Merge over the stored settings (not the resolved ones, so
            // the derived participant default is never frozen into
            // storage) so a partial update keeps the other values.
            $data['utilities_settings'] = UtilitiesSettings::resolve(array_merge(
                $storedSettings,
                $incomingSettings,
                $settingsOverrides,
            ));
        }
        if ($request->has('dashboard_settings')) {
            $data['dashboard_settings'] = DashboardSettings::resolve($request->dashboard_settings);
        }
        if ($request->has('business_settings')) {
            $existing = $household->resolvedBusinessSettings();
            $incoming = $request->business_settings;
            if (is_array($incoming) && ! array_key_exists('shopify_last_synced_at', $incoming)) {
                $incoming['shopify_last_synced_at'] = $existing['shopify_last_synced_at'] ?? null;
            }
            if (is_array($incoming) && ! array_key_exists('sumup_last_synced_at', $incoming)) {
                $incoming['sumup_last_synced_at'] = $existing['sumup_last_synced_at'] ?? null;
            }
            $data['business_settings'] = BusinessSettings::resolve($incoming);
        }
        if ($request->has('savings_settings')) {
            $data['savings_settings'] = SavingsSettings::resolve($request->savings_settings);
        }
        if ($request->has('debts_settings')) {
            $data['debts_settings'] = DebtsSettings::resolve($request->debts_settings);
        }
        if ($request->has('pocket_money_settings')) {
            $data['pocket_money_settings'] = PocketMoneySettings::resolve($request->pocket_money_settings);
        }
        if ($request->has('insurance_settings')) {
            $data['insurance_settings'] = InsuranceSettings::resolve($request->insurance_settings);
        }
        if ($request->has('rental_settings')) {
            $data['rental_settings'] = RentalSettings::resolve($request->rental_settings);
        }
        if ($request->has('meters_settings')) {
            $data['meters_settings'] = MetersSettings::resolve($request->meters_settings);
        }
        if ($request->exists('utility_templates')) {
            $householdSensitive = $householdSensitive ?? $this->crypto->householdSensitive($household);
            $householdSensitive['utility_templates'] = UtilityTemplates::resolve($request->input('utility_templates', []));
        }
        if ($request->filled('shopify_access_token')) {
            $token = trim($request->shopify_access_token);
            if (! str_starts_with($token, 'shpat_') && ! str_starts_with($token, 'shpua_')) {
                throw new HttpResponseException(response()->json([
                    'message' => 'A Shopify Admin API token shpat_ vagy shpua_ előtaggal kezdődik.',
                    'errors' => ['shopify_access_token' => ['Érvénytelen token formátum.']],
                ], 422));
            }
            $data['shopify_access_token'] = $token;
        }

        if ($householdSensitive !== null) {
            $this->crypto->persistHouseholdSensitive($household, $householdSensitive);
        }

        if (! empty($data)) {
            $household->update($data);
        } elseif ($householdSensitive !== null) {
            $household->saveQuietly();
        }

        return $household->fresh()->load('users');
    }

    private function assertTierAllowsModuleSettings(User $user, UpdateHouseholdRequest $request): void
    {
        $moduleLabels = [
            'savings' => 'Megtakarítás',
            'debts' => 'Tartozások',
            'utilities' => 'Rezsi',
            'meters' => 'Közműórák',
            'business' => 'Vállalkozás',
            'pocket_money' => 'Zsebpénz',
            'insurance' => 'Biztosítások',
            'rental' => 'Bérbeadás',
            'receivables' => 'Kintlévőség',
        ];

        foreach (['budget', 'savings', 'debts', 'utilities', 'meters', 'business', 'pocket_money', 'insurance', 'rental', 'receivables'] as $module) {
            $key = "{$module}_enabled";
            if ($request->has($key) && $request->boolean($key) && ! $user->lifetime_admin && ! PlatformModules::isReleased($module)) {
                $label = $moduleLabels[$module] ?? $module;
                throw new HttpResponseException(response()->json([
                    'message' => PlatformModules::releaseBlockedMessage($module),
                    'errors' => [$key => ['A modul még nem érhető el.']],
                ], 422));
            }
            if ($request->has($key) && $request->boolean($key) && ! AccessControl::canAccessModuleByTier($user, $module)) {
                $label = $moduleLabels[$module] ?? $module;
                throw new HttpResponseException(response()->json([
                    'message' => "A(z) {$label} modul nem érhető el a jelenlegi csomagodban.",
                    'errors' => [$key => ['Előfizetés szükséges.']],
                ], 422));
            }
        }

        if ($request->has('shopify_import_enabled') && $request->boolean('shopify_import_enabled') && ! AccessControl::canUseFeature($user, 'shopify_import')) {
            throw new HttpResponseException(response()->json([
                'message' => 'A Shopify import nem érhető el a jelenlegi csomagodban.',
                'errors' => ['shopify_import_enabled' => ['Premium előfizetés szükséges.']],
            ], 422));
        }

        if ($request->has('woocommerce_import_enabled') && $request->boolean('woocommerce_import_enabled') && ! AccessControl::canUseFeature($user, 'woocommerce_import')) {
            throw new HttpResponseException(response()->json([
                'message' => 'A WooCommerce import nem érhető el a jelenlegi csomagodban.',
                'errors' => ['woocommerce_import_enabled' => ['Premium előfizetés szükséges.']],
            ], 422));
        }

        if ($request->has('unas_import_enabled') && $request->boolean('unas_import_enabled') && ! AccessControl::canUseFeature($user, 'unas_import')) {
            throw new HttpResponseException(response()->json([
                'message' => 'Az UNAS import nem érhető el a jelenlegi csomagodban.',
                'errors' => ['unas_import_enabled' => ['Premium előfizetés szükséges.']],
            ], 422));
        }

        if ($request->has('sumup_import_enabled') && $request->boolean('sumup_import_enabled') && ! AccessControl::canUseFeature($user, 'sumup_import')) {
            throw new HttpResponseException(response()->json([
                'message' => 'A SumUp import nem érhető el a jelenlegi csomagodban.',
                'errors' => ['sumup_import_enabled' => ['Premium előfizetés szükséges.']],
            ], 422));
        }

        if ($request->has('utility_split_enabled') && $request->boolean('utility_split_enabled') && ! AccessControl::canUseFeature($user, 'utility_split')) {
            throw new HttpResponseException(response()->json([
                'message' => 'A rezsi megosztás nem érhető el a jelenlegi csomagodban.',
                'errors' => ['utility_split_enabled' => ['Pro előfizetés szükséges.']],
            ], 422));
        }
    }

    public function updateInviteCode(User $actor, UpdateInviteCodeRequest $request): array
    {
        if ($actor->role !== 'admin') {
            throw new AuthorizationException('Nincs jogosultságod.');
        }

        $household = $actor->household;
        $household->update(['invite_code' => $request->invite_code]);

        return ['invite_code' => $household->invite_code];
    }

    public function updateMember(User $actor, User $member, UpdateMemberRequest $request): array
    {
        if ($actor->role !== 'admin') {
            throw new AuthorizationException('Nincs jogosultságod.');
        }

        if ($member->household_id !== $actor->household_id) {
            throw new NotFoundHttpException('A felhasználó nem tagja a háztartásodnak.');
        }

        $previousRole = $member->role;
        $household = $actor->household;
        $data = $request->only(['role', 'permissions']);
        $newRole = $data['role'] ?? $previousRole;

        if ($newRole === HouseholdRole::PARTIAL) {
            // A partial member only ever sees the shared utilities, and
            // becoming partial makes them the utility-split partner.
            $this->assertUtilitySplitPartnerSlot($household, $member);
            $data['permissions'] = ['utilities'];
        }

        DB::transaction(function () use ($member, $household, $data, $previousRole, $newRole) {
            $member->update($data);

            if ($newRole === HouseholdRole::PARTIAL) {
                $household->update([
                    'utility_split_partner_id' => $member->id,
                    'utility_split_enabled' => true,
                ]);
                UtilitySplitParticipants::ensurePartialParticipant($household, $member);
            } elseif ($previousRole === HouseholdRole::PARTIAL
                && (int) $household->utility_split_partner_id === (int) $member->id) {
                // No longer the partial partner: clear the partner and
                // turn the split off (settlement history stays). Without
                // a partner an enabled split would halve every bill.
                $household->update([
                    'utility_split_partner_id' => null,
                    'utility_split_enabled' => false,
                ]);
            }
        });

        if ($member->role !== $previousRole) {
            $this->audit->record(
                'member.role_changed',
                $actor->id,
                $actor->household_id,
                'user',
                $member->id,
                [
                    'target_name' => trim($member->first_name.' '.$member->last_name) ?: $member->username,
                    'from_role' => $previousRole,
                    'to_role' => $member->role,
                ],
            );
        }

        return (new UserResource($member->fresh()))->resolve();
    }

    public function addMember(User $actor, AddMemberRequest $request): array
    {
        if ($actor->role !== 'admin') {
            throw new AuthorizationException('Nincs jogosultságod.');
        }

        $household = $actor->household;
        $isPartial = $request->role === HouseholdRole::PARTIAL;
        if ($isPartial) {
            $this->assertUtilitySplitPartnerSlot($household, null);
        }

        $member = DB::transaction(function () use ($actor, $household, $request, $isPartial) {
            $member = User::create([
                'first_name' => $request->first_name,
                'last_name' => $request->last_name,
                'username' => $request->username,
                'password' => Hash::make($request->password),
                'must_change_password' => true,
                'household_id' => $actor->household_id,
                'role' => $request->role,
                // A partial member only ever sees the shared utilities,
                // whatever permissions the client sent.
                'permissions' => $isPartial ? ['utilities'] : $request->permissions,
            ]);

            if ($isPartial) {
                $household->update([
                    'utility_split_partner_id' => $member->id,
                    'utility_split_enabled' => true,
                ]);
                UtilitySplitParticipants::ensurePartialParticipant($household, $member);
            }

            return $member;
        });

        return (new UserResource($member))->resolve();
    }

    /**
     * Only one partial member can be the utility-split partner. If a
     * different partial member already holds that spot, reject the role
     * change instead of silently stealing it; a partner who is not
     * partial is simply replaced by the new partial member.
     */
    private function assertUtilitySplitPartnerSlot(Household $household, ?User $candidate): void
    {
        $partnerId = $household->utility_split_partner_id;
        if ($partnerId === null || ($candidate !== null && (int) $partnerId === (int) $candidate->id)) {
            return;
        }

        $partner = User::query()
            ->where('household_id', $household->id)
            ->find($partnerId);

        if ($partner !== null && $partner->role === HouseholdRole::PARTIAL) {
            throw ValidationException::withMessages([
                'role' => 'Csak egy részleges tag lehet a rezsi elszámolás partnere, és ez a hely már foglalt.',
            ]);
        }
    }

    public function deleteMember(User $actor, User $member): array
    {
        if ($actor->role !== 'admin') {
            throw new AuthorizationException('Nincs jogosultságod.');
        }

        if ($member->id === $actor->id) {
            throw new HttpResponseException(response()->json([
                'message' => 'Magadat nem törölheted.',
            ], 400));
        }

        if ($member->household_id !== $actor->household_id) {
            throw new NotFoundHttpException('A felhasználó nem tagja a háztartásodnak.');
        }

        $household = $actor->household;
        if ($household->utility_split_partner_id === $member->id) {
            $household->update(['utility_split_partner_id' => null]);
        }
        UtilitySplitParticipants::removeParticipant($household, (int) $member->id);

        $removedName = trim($member->first_name.' '.$member->last_name) ?: $member->username;
        $removedId = $member->id;
        $member->tokens()->delete();
        $member->delete();

        $this->audit->record(
            'member.removed',
            $actor->id,
            $actor->household_id,
            'user',
            $removedId,
            ['target_name' => $removedName],
        );

        return ['message' => 'Tag fiókja törölve.'];
    }

    public function updateCategories(Household $household, array $categories): array
    {
        $household->update(['categories' => $categories]);

        return $household->categories;
    }

    public function destroy(User $actor, DestroyHouseholdRequest $request): void
    {
        if ($actor->role !== 'admin') {
            throw new AuthorizationException('Csak az adminisztrátor törölheti a háztartást.');
        }

        $household = $actor->household;

        if (trim($request->confirm_name) !== trim($household->name)) {
            throw new HttpResponseException(response()->json([
                'message' => 'A megerősítő szövegnek pontosan a háztartás nevét kell beírnod.',
            ], 422));
        }

        $this->destroyHousehold($household);
    }

    public function destroyHousehold(Household $household): void
    {
        DB::transaction(function () use ($household) {
            $household->update(['utility_split_partner_id' => null]);

            $household->users()->each(function (User $user) {
                $user->tokens()->delete();
                $user->delete();
            });

            $household->delete();
        });
    }
}
