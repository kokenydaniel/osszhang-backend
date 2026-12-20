<?php

namespace App\Services;

use App\Models\Attachment;
use App\Models\Debt;
use App\Models\Household;
use App\Models\InsurancePolicy;
use App\Models\RentalProperty;
use App\Models\Saving;
use App\Models\LedgerEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UtilityDocumentExtraction;
use App\Support\HouseholdFileCipher;
use App\Support\HouseholdFileStorage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class AttachmentService
{
    public function __construct(
        private readonly TransactionSensitiveData $transactionSensitive,
        private readonly FileScanService $fileScan,
        private readonly AuditLogService $audit,
    ) {}
    public function store(
        Household $household,
        User $user,
        Model $attachable,
        UploadedFile $file,
    ): array {
        $this->assertAttachableOwnedByHousehold($household, $attachable);

        // Scan the plaintext before it is encrypted/stored. Without a
        // configured scanner this honestly stays pending_scan.
        $scanStatus = $this->fileScan->scanUploadedFile($file);

        $scope = HouseholdFileCipher::householdScope($household->id);
        $dir = 'h/'.$household->id.'/'.Str::snake(class_basename($attachable));
        $stored = HouseholdFileStorage::store($scope, $dir, $file);

        $attachment = Attachment::create([
            'household_id' => $household->id,
            'uploaded_by' => $user->id,
            'attachable_type' => $attachable->getMorphClass(),
            'attachable_id' => $attachable->getKey(),
            'disk' => $stored['disk'],
            'path' => $stored['path'],
            'original_name' => $stored['original_name'],
            'mime' => $stored['mime'],
            'size_bytes' => $stored['size_bytes'],
            'scan_status' => $scanStatus,
            'scan_checked_at' => $scanStatus === FileScanService::STATUS_PENDING ? null : now(),
        ]);

        $this->audit->record(
            'attachment.uploaded',
            $user->id,
            $household->id,
            'attachment',
            $attachment->id,
            $this->privatePayloadFor($attachable),
        );

        return $this->format($attachment);
    }

    public function listFor(Model $attachable, ?Household $household = null): array
    {
        return Attachment::query()
            ->when($household !== null, fn ($q) => $q->where('household_id', $household->id))
            ->where('attachable_type', $attachable->getMorphClass())
            ->where('attachable_id', $attachable->getKey())
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (Attachment $a) => $this->format($a))
            ->all();
    }

    public function delete(Attachment $attachment, ?User $actor = null): void
    {
        // A linked utility document shares its stored file with the
        // extraction record; deleting the attachment alone would break
        // undo/relink and leave the bill pointing at a missing document.
        // Unlinking goes through the document undo endpoint instead.
        if (UtilityDocumentExtraction::query()->where('attachment_id', $attachment->id)->exists()) {
            abort(409, 'Ez a számladokumentum rezsitételhez van kapcsolva. A kapcsolást a számla csatolásánál tudod visszavonni.');
        }
        $householdId = $attachment->household_id;
        $attachmentId = $attachment->id;
        $payload = $this->privatePayloadFor($attachment->attachable);
        HouseholdFileStorage::delete($attachment->disk, $attachment->path);
        $attachment->delete();

        if ($actor !== null) {
            $this->audit->record('attachment.deleted', $actor->id, $householdId, 'attachment', $attachmentId, $payload);
        }
    }

    /**
     * Attachments on a private-wallet transaction are private to the
     * wallet owner: their audit entries are hidden from everyone else.
     */
    private function privatePayloadFor(?Model $attachable): ?array
    {
        if ($attachable instanceof Transaction && $attachable->wallet_id) {
            $wallet = $attachable->wallet;
            if ($wallet !== null && ! $wallet->is_shared && $wallet->owner_id !== null) {
                return ['visibility' => 'private', 'private_owner_id' => (int) $wallet->owner_id];
            }
        }

        return null;
    }

    public function downloadResponse(Attachment $attachment): Response
    {
        FileScanService::assertDownloadable($attachment->scan_status);

        return HouseholdFileStorage::downloadResponse(
            HouseholdFileCipher::householdScope($attachment->household_id),
            $attachment->disk,
            $attachment->path,
            $attachment->original_name,
            $attachment->mime,
            $attachment->size_bytes > 0 ? $attachment->size_bytes : null,
        );
    }

    public function resolveInsurancePolicy(Household $household, int $policyId): InsurancePolicy
    {
        return InsurancePolicy::query()
            ->where('household_id', $household->id)
            ->whereKey($policyId)
            ->firstOrFail();
    }

    public function resolveRentalProperty(Household $household, int $propertyId): RentalProperty
    {
        return RentalProperty::query()
            ->where('household_id', $household->id)
            ->whereKey($propertyId)
            ->firstOrFail();
    }

    public function resolveDebt(User $user, int $debtId): Debt
    {
        return Debt::query()
            ->accessibleTo($user)
            ->whereKey($debtId)
            ->firstOrFail();
    }

    public function resolveLedgerEntry(Household $household, int $ledgerEntryId): LedgerEntry
    {
        $entry = LedgerEntry::query()->whereKey($ledgerEntryId)->first();

        abort_if($entry === null, 404);

        if ($entry->transaction_id) {
            $transaction = Transaction::query()->whereKey($entry->transaction_id)->firstOrFail();
            abort_if($transaction->household_id !== $household->id, 404);

            return $entry;
        }

        if ($entry->saving_id) {
            $saving = Saving::query()->whereKey($entry->saving_id)->firstOrFail();
            abort_if($saving->household_id !== $household->id, 404);

            return $entry;
        }

        // Orphan entry (no owning transaction/saving): never expose it.
        abort(404);
    }

    public function resolveBudgetLedgerItem(Household $household, int $transactionId, int $itemId): LedgerEntry
    {
        $transaction = Transaction::query()
            ->where('household_id', $household->id)
            ->whereKey($transactionId)
            ->firstOrFail();

        $existing = LedgerEntry::query()
            ->where('transaction_id', $transaction->id)
            ->whereKey($itemId)
            ->first();

        if ($existing) {
            return $existing;
        }

        $sensitive = $this->transactionSensitive->resolve($transaction, $household);
        $subItems = $sensitive['subItems'] ?? [];
        $item = collect($subItems)->first(fn (array $i) => (int) ($i['id'] ?? 0) === $itemId);
        abort_unless($item, 404);

        $matched = LedgerEntry::query()
            ->where('transaction_id', $transaction->id)
            ->where('date', $item['date'])
            ->where('amount', (float) ($item['amount'] ?? 0))
            ->where('reason', (string) ($item['reason'] ?? ''))
            ->first();

        $entry = $matched ?? LedgerEntry::create([
            'transaction_id' => $transaction->id,
            'date' => $item['date'],
            'amount' => (float) ($item['amount'] ?? 0),
            'reason' => (string) ($item['reason'] ?? ''),
        ]);

        if ($itemId !== (int) $entry->id) {
            $sensitive['subItems'] = collect($subItems)
                ->map(function (array $i) use ($itemId, $entry) {
                    if ((int) ($i['id'] ?? 0) !== $itemId) {
                        return $i;
                    }

                    return [...$i, 'id' => (int) $entry->id];
                })
                ->values()
                ->all();

            $this->transactionSensitive->persistSensitive($transaction, $household, $sensitive);
            $transaction->save();
        }

        return $entry;
    }

    public function assertHouseholdOwnsAttachment(Household $household, Attachment $attachment): void
    {
        abort_if($attachment->household_id !== $household->id, 404);
    }

    private function assertAttachableOwnedByHousehold(Household $household, Model $attachable): void
    {
        if ($attachable instanceof Transaction) {
            abort_if($attachable->household_id !== $household->id, 404);

            return;
        }

        if ($attachable instanceof LedgerEntry) {
            $this->resolveLedgerEntry($household, (int) $attachable->getKey());

            return;
        }

        if ($attachable instanceof InsurancePolicy) {
            abort_if($attachable->household_id !== $household->id, 404);
            abort_unless($household->insurance_enabled, 403, 'A biztosítások modul nincs bekapcsolva.');

            return;
        }

        if ($attachable instanceof RentalProperty) {
            abort_if($attachable->household_id !== $household->id, 404);
            abort_unless($household->rental_enabled, 403, 'A bérbeadás modul nincs bekapcsolva.');

            return;
        }

        if ($attachable instanceof Debt) {
            abort_if($attachable->household_id !== $household->id, 404);

            return;
        }

        abort(422, 'Nem támogatott csatolás.');
    }

    private function format(Attachment $attachment): array
    {
        return [
            'id' => $attachment->id,
            'originalName' => $attachment->original_name,
            'mime' => $attachment->mime,
            'sizeBytes' => $attachment->size_bytes,
            'scanStatus' => $attachment->scan_status ?? FileScanService::STATUS_LEGACY,
            'createdAt' => $attachment->created_at?->toIso8601String(),
        ];
    }
}
