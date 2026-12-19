<?php

namespace App\Services\UtilityAgent;

use App\Models\Household;
use App\Models\Meter;
use App\Models\User;
use App\Models\Utility;
use App\Models\UtilityServiceRecord;
use App\Services\EncryptedRecordService;
use App\Services\HouseholdCipherService;
use App\Support\HouseholdRole;
use App\Support\UtilityAgentFields;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Utility services/contracts: several properties, meters and contracts
 * per household. Contract details are encrypted with the household
 * cipher (same pattern as bills/meters); only household_id and
 * service_type are plain. Deleting a service only unlinks bills and
 * meters — it never deletes them.
 */
class UtilityServiceManager
{
    public function __construct(
        private readonly HouseholdCipherService $cipher,
        private readonly EncryptedRecordService $crypto,
    ) {}

    public static function tablesReady(): bool
    {
        return Schema::hasTable('utility_services');
    }

    /** @return array<string, mixed> decrypted contract fields (all keys, nulls included) */
    public function fields(UtilityServiceRecord $service, Household $household): array
    {
        $resolved = [];
        if ($service->encrypted_payload) {
            try {
                $resolved = $this->cipher->decrypt($household, $service->encrypted_payload) ?? [];
            } catch (\Throwable) {
                $resolved = [];
            }
        }

        return UtilityAgentFields::normalizeServiceFields(is_array($resolved) ? $resolved : []);
    }

    public function persistFields(UtilityServiceRecord $service, Household $household, array $fields): void
    {
        $this->cipher->ensureCipherKey($household);
        $service->encrypted_payload = $this->cipher->encrypt(
            $household,
            UtilityAgentFields::normalizeServiceFields($fields),
        );
    }

    /**
     * @param  int[]|null  $visibleBillIds  when set (partial member), only
     *                                      services linked to a visible bill are returned,
     *                                      billIds are filtered and contract
     *                                      money fields are hidden
     * @return array<int, array<string, mixed>>
     */
    public function listForHousehold(Household $household, ?User $viewer = null): array
    {
        if (! self::tablesReady()) {
            return [];
        }

        $partial = $viewer !== null && $viewer->role === HouseholdRole::PARTIAL;
        $visibleBillIds = $partial ? $this->visibleBillIdsForPartial($household, $viewer) : null;

        return UtilityServiceRecord::query()
            ->where('household_id', $household->id)
            ->orderBy('id')
            ->get()
            ->map(fn (UtilityServiceRecord $service) => $this->format($service, $household, $visibleBillIds))
            ->filter(fn (array $service) => $visibleBillIds === null || $service['billIds'] !== [])
            ->values()
            ->all();
    }

    /** @param int[]|null $visibleBillIds */
    public function format(UtilityServiceRecord $service, Household $household, ?array $visibleBillIds = null): array
    {
        $fields = $this->fields($service, $household);
        $partialView = $visibleBillIds !== null;

        $billIds = Utility::query()
            ->where('household_id', $household->id)
            ->where('utility_service_id', $service->id)
            ->orderByDesc('due_date')->orderByDesc('id')
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($partialView) {
            $billIds = array_values(array_intersect($billIds, $visibleBillIds));
        }

        $meterIds = $partialView ? [] : Meter::query()
            ->where('household_id', $household->id)
            ->where('utility_service_id', $service->id)
            ->orderBy('id')
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        if ($partialView) {
            // A partial participant only sees their own share of the
            // shared bills; contract money/location details stay hidden.
            foreach (['advanceAmount', 'baseFee', 'discountedLimit', 'discountedUnitPrice',
                'overLimitUnitPrice', 'weatherLatitude', 'weatherLongitude', 'occupants'] as $hidden) {
                $fields[$hidden] = null;
            }
        }

        return [
            'id' => $service->id,
            'name' => $fields['name'],
            'serviceType' => $service->service_type,
            'propertyLabel' => $fields['propertyLabel'],
            'providerName' => $fields['providerName'],
            'contractType' => $fields['contractType'],
            'settlementMode' => $fields['settlementMode'],
            'tariffName' => $fields['tariffName'],
            'unit' => $fields['unit'],
            'currency' => $fields['currency'] ?? 'HUF',
            'advanceAmount' => $fields['advanceAmount'],
            'baseFee' => $fields['baseFee'],
            'discountedLimit' => $fields['discountedLimit'],
            'discountedUnitPrice' => $fields['discountedUnitPrice'],
            'overLimitUnitPrice' => $fields['overLimitUnitPrice'],
            'weatherLocationLabel' => $fields['weatherLocationLabel'],
            'weatherLatitude' => $fields['weatherLatitude'],
            'weatherLongitude' => $fields['weatherLongitude'],
            'occupants' => $fields['occupants'],
            'meterIds' => $meterIds,
            'billIds' => $billIds,
            'createdAt' => $service->created_at?->toIso8601String(),
            'updatedAt' => $service->updated_at?->toIso8601String(),
        ];
    }

    public function create(Household $household, array $input): array
    {
        return DB::transaction(function () use ($household, $input) {
            $service = new UtilityServiceRecord([
                'household_id' => $household->id,
                'service_type' => UtilityAgentFields::normalizeServiceType($input['serviceType'] ?? null) ?? 'other',
            ]);
            $this->persistFields($service, $household, $input);
            $service->save();
            $this->applyLinks($household, $service, $input);

            return $this->format($service->fresh(), $household);
        });
    }

    public function update(Household $household, int $id, array $input): array
    {
        $service = $this->findForHousehold($household, $id);

        return DB::transaction(function () use ($household, $service, $input) {
            if (array_key_exists('serviceType', $input)) {
                $service->service_type = UtilityAgentFields::normalizeServiceType($input['serviceType'])
                    ?? $service->service_type;
            }
            $fields = $this->fields($service, $household);
            foreach (UtilityAgentFields::SERVICE_FIELDS as $field => $kind) {
                if (array_key_exists($field, $input)) {
                    $fields[$field] = $input[$field];
                }
            }
            $this->persistFields($service, $household, $fields);
            $service->save();
            $this->applyLinks($household, $service, $input);

            return $this->format($service->fresh(), $household);
        });
    }

    /** Delete only the service; bills/meters survive with null links. */
    public function delete(Household $household, int $id): void
    {
        $service = $this->findForHousehold($household, $id);

        DB::transaction(function () use ($household, $service) {
            Utility::query()->where('household_id', $household->id)
                ->where('utility_service_id', $service->id)
                ->update(['utility_service_id' => null]);
            Meter::query()->where('household_id', $household->id)
                ->where('utility_service_id', $service->id)
                ->update(['utility_service_id' => null]);
            $service->delete();
        });
    }

    public function findForHousehold(Household $household, int $id): UtilityServiceRecord
    {
        return UtilityServiceRecord::query()
            ->where('household_id', $household->id)
            ->findOrFail($id);
    }

    /** Validate a service link from another payload; returns the id or null. */
    public function validateServiceId(Household $household, mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! self::tablesReady()) {
            throw new \InvalidArgumentException('A szolgáltatás nem található.');
        }
        $exists = UtilityServiceRecord::query()
            ->where('household_id', $household->id)
            ->whereKey((int) $value)
            ->exists();
        if (! $exists) {
            throw new \InvalidArgumentException('A szolgáltatás nem található ebben a háztartásban.');
        }

        return (int) $value;
    }

    public function validateMeterId(Household $household, mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $exists = Meter::query()->where('household_id', $household->id)
            ->whereKey((int) $value)->exists();
        if (! $exists) {
            throw new \InvalidArgumentException('A közműóra nem található ebben a háztartásban.');
        }

        return (int) $value;
    }

    /**
     * Bill ids a partial participant may see: bills whose participant
     * snapshot includes them, or legacy shared bills when they are the
     * configured split partner. Private bills of others are excluded.
     *
     * @return int[]
     */
    public function visibleBillIdsForPartial(Household $household, User $viewer): array
    {
        $partnerId = $household->utility_split_partner_id !== null
            ? (int) $household->utility_split_partner_id
            : null;

        return Utility::query()
            ->where('household_id', $household->id)
            ->get()
            ->filter(function (Utility $bill) use ($household, $viewer, $partnerId) {
                $resolved = $this->crypto->utilityResolved($bill, $household);
                $privateOwner = $resolved['privateOwnerUserId'] ?? null;
                if ($privateOwner !== null) {
                    return (int) $privateOwner === (int) $viewer->id;
                }
                $participants = $resolved['splitParticipants'] ?? null;
                if (is_array($participants) && $participants !== []) {
                    foreach ($participants as $participant) {
                        if ((int) ($participant['userId'] ?? 0) === (int) $viewer->id) {
                            return true;
                        }
                    }

                    return false;
                }

                return ($resolved['split_rule'] ?? 'shared') === 'shared'
                    && $partnerId === (int) $viewer->id;
            })
            ->map(fn (Utility $bill) => (int) $bill->id)
            ->values()
            ->all();
    }

    /** Share percent of a user on a bill (for partial-view amounts). */
    public function sharePercentFor(Household $household, Utility $bill, User $viewer): float
    {
        $resolved = $this->crypto->utilityResolved($bill, $household);
        $participants = $resolved['splitParticipants'] ?? null;
        if (is_array($participants)) {
            foreach ($participants as $participant) {
                if ((int) ($participant['userId'] ?? 0) === (int) $viewer->id) {
                    return (float) ($participant['percent'] ?? 0);
                }
            }
        }
        if ((int) ($household->utility_split_partner_id ?? 0) === (int) $viewer->id) {
            return (float) ($resolved['partnerSharePercent'] ?? 50);
        }

        return 0.0;
    }

    private function applyLinks(Household $household, UtilityServiceRecord $service, array $input): void
    {
        if (array_key_exists('meterIds', $input) && is_array($input['meterIds'])) {
            $meterIds = array_values(array_unique(array_map('intval', $input['meterIds'])));
            $valid = Meter::query()->where('household_id', $household->id)
                ->whereIn('id', $meterIds)->pluck('id')->map(fn ($id) => (int) $id)->all();
            if (count($valid) !== count($meterIds)) {
                throw new \InvalidArgumentException('A közműóra nem található ebben a háztartásban.');
            }
            Meter::query()->where('household_id', $household->id)
                ->where('utility_service_id', $service->id)
                ->whereNotIn('id', $valid ?: [0])
                ->update(['utility_service_id' => null]);
            if ($valid !== []) {
                Meter::query()->whereIn('id', $valid)
                    ->update(['utility_service_id' => $service->id]);
            }
        }

        if (array_key_exists('billIds', $input) && is_array($input['billIds'])) {
            $billIds = array_values(array_unique(array_map('intval', $input['billIds'])));
            $valid = Utility::query()->where('household_id', $household->id)
                ->whereIn('id', $billIds)->pluck('id')->map(fn ($id) => (int) $id)->all();
            if (count($valid) !== count($billIds)) {
                throw new \InvalidArgumentException('A számla nem található ebben a háztartásban.');
            }
            Utility::query()->where('household_id', $household->id)
                ->where('utility_service_id', $service->id)
                ->whereNotIn('id', $valid ?: [0])
                ->update(['utility_service_id' => null]);
            if ($valid !== []) {
                Utility::query()->whereIn('id', $valid)
                    ->update(['utility_service_id' => $service->id]);
            }
        }
    }
}
