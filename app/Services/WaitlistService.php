<?php

namespace App\Services;

use App\Models\User;
use App\Models\WaitlistEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Public registration waitlist.
 *
 * Registering publicly only creates a pending waitlist entry — no
 * user, no household, no token — until a platform admin approves it.
 * Household invitations are a separate, unchanged flow.
 */
class WaitlistService
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly AuditLogService $audit,
    ) {}

    /**
     * Join the waitlist. Duplicate-safe and generic: an e-mail that
     * already has an account or a pending entry gets the exact same
     * answer, and no second entry is created.
     */
    public function join(array $validated): array
    {
        $email = Str::lower(trim((string) $validated['email']));

        [$firstName, $lastName] = $this->splitName($validated);

        $alreadyKnown = User::where('email', $email)->exists()
            || WaitlistEntry::where('email', $email)
                ->where('status', WaitlistEntry::STATUS_PENDING)
                ->exists();

        if (! $alreadyKnown) {
            WaitlistEntry::create([
                'first_name' => $firstName,
                'last_name' => $lastName,
                'username' => ! empty($validated['username'])
                    ? Str::lower(trim((string) $validated['username']))
                    : null,
                'email' => $email,
                'password_hash' => Hash::make((string) $validated['password']),
                'household_name' => trim((string) $validated['household_name']),
                'status' => WaitlistEntry::STATUS_PENDING,
            ]);
        }

        return [
            'status' => 'waitlisted',
            'message' => 'Köszönjük a jelentkezést! Felkerültél a várólistára — amint jóváhagyjuk, be tudsz lépni a megadott e-mail címmel és jelszóval.',
        ];
    }

    /** @return array<int, array> newest first */
    public function list(?string $status = null): array
    {
        return WaitlistEntry::query()
            ->when($status !== null && $status !== '', fn ($q) => $q->where('status', $status))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (WaitlistEntry $entry) => $this->present($entry))
            ->all();
    }

    /**
     * Approve: create the household and its owner from the stored
     * data (the password hash is reused, never the plain password),
     * then clear the hash from the entry.
     */
    public function approve(User $admin, int $id): array
    {
        return DB::transaction(function () use ($admin, $id) {
            $entry = WaitlistEntry::whereKey($id)->lockForUpdate()->firstOrFail();

            if ($entry->status === WaitlistEntry::STATUS_APPROVED) {
                return $this->present($entry);
            }
            if ($entry->status !== WaitlistEntry::STATUS_PENDING || ! $entry->password_hash) {
                throw ValidationException::withMessages([
                    'waitlist' => ['Ez a jelentkezés már el lett bírálva.'],
                ]);
            }
            if (User::where('email', $entry->email)->exists()) {
                throw ValidationException::withMessages([
                    'waitlist' => ['Ezzel az e-mail címmel már van fiók.'],
                ]);
            }

            $owner = $this->auth->createHouseholdOwner([
                'first_name' => $entry->first_name,
                'last_name' => $entry->last_name,
                'username' => $entry->username,
                'email' => $entry->email,
                'household_name' => $entry->household_name,
            ], $entry->password_hash);

            $entry->update([
                'status' => WaitlistEntry::STATUS_APPROVED,
                'password_hash' => null,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
                'created_user_id' => $owner->id,
                'created_household_id' => $owner->household_id,
            ]);

            $this->audit->record(
                'waitlist.approved',
                $admin->id,
                $owner->household_id,
                'waitlist_entry',
                $entry->id,
                ['email' => $entry->email],
            );

            return $this->present($entry->fresh());
        });
    }

    public function reject(User $admin, int $id): array
    {
        return DB::transaction(function () use ($admin, $id) {
            $entry = WaitlistEntry::whereKey($id)->lockForUpdate()->firstOrFail();

            if ($entry->status === WaitlistEntry::STATUS_REJECTED) {
                return $this->present($entry);
            }
            if ($entry->status !== WaitlistEntry::STATUS_PENDING) {
                throw ValidationException::withMessages([
                    'waitlist' => ['Ez a jelentkezés már el lett bírálva.'],
                ]);
            }

            $entry->update([
                'status' => WaitlistEntry::STATUS_REJECTED,
                'password_hash' => null,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
            ]);

            $this->audit->record(
                'waitlist.rejected',
                $admin->id,
                null,
                'waitlist_entry',
                $entry->id,
                ['email' => $entry->email],
            );

            return $this->present($entry->fresh());
        });
    }

    public function present(WaitlistEntry $entry): array
    {
        return [
            'id' => $entry->id,
            'name' => trim($entry->first_name.' '.$entry->last_name),
            'email' => $entry->email,
            'householdName' => $entry->household_name,
            'status' => $entry->status,
            'createdAt' => $entry->created_at?->toIso8601String(),
        ];
    }

    /** Accept either first_name/last_name or a single name field. */
    private function splitName(array $validated): array
    {
        if (! empty($validated['first_name'])) {
            return [trim((string) $validated['first_name']), trim((string) ($validated['last_name'] ?? ''))];
        }

        $parts = preg_split('/\s+/', trim((string) ($validated['name'] ?? '')), 2) ?: [];

        return [$parts[0] ?? '', $parts[1] ?? ''];
    }
}
