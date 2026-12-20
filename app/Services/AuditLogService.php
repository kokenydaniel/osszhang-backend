<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;

class AuditLogService
{
    public function record(
        string $action,
        ?int $userId = null,
        ?int $householdId = null,
        ?string $subjectType = null,
        ?int $subjectId = null,
        ?array $payload = null,
        ?Request $request = null,
    ): AuditLog {
        return AuditLog::create([
            'action' => $action,
            'user_id' => $userId,
            'household_id' => $householdId,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'payload' => $payload,
            'ip' => $request?->ip(),
        ]);
    }

    public function listRecent(int $limit = 100): array
    {
        return AuditLog::query()
            ->with(['user:id,first_name,last_name,username', 'household:id,name'])
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get()
            ->map(fn (AuditLog $log) => [
                'id' => $log->id,
                'action' => $log->action,
                'user' => $log->user ? [
                    'id' => $log->user->id,
                    'name' => trim($log->user->first_name.' '.$log->user->last_name) ?: $log->user->username,
                ] : null,
                'household' => $log->household ? ['id' => $log->household->id, 'name' => $log->household->name] : null,
                'subject_type' => $log->subject_type,
                'subject_id' => $log->subject_id,
                'payload' => $log->payload,
                'ip' => $log->ip,
                'created_at' => $log->created_at?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * Household-visible audit log, newest first.
     *
     * Only safe fields are exposed: who did what and when. Payloads
     * (which may hold amounts, e-mails or other metadata) are never
     * returned, and entries marked private for another member are
     * hidden entirely — private-wallet activity stays private even
     * from the household owner.
     *
     * @return array<int, array{id:int, actorName:?string, action:string, subjectType:?string, subjectId:?int, summary:string, createdAt:?string}>
     */
    public function listForHousehold(User $viewer, int $limit = 200): array
    {
        return AuditLog::query()
            ->where('household_id', $viewer->household_id)
            ->with(['user:id,first_name,last_name,username'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit * 2)
            ->get()
            ->filter(fn (AuditLog $log) => ! $this->isPrivateForOther($log, $viewer))
            ->take($limit)
            ->map(fn (AuditLog $log) => [
                'id' => $log->id,
                'actorName' => $log->user
                    ? (trim($log->user->first_name.' '.$log->user->last_name) ?: $log->user->username)
                    : null,
                'action' => $log->action,
                'subjectType' => $log->subject_type,
                'subjectId' => $log->subject_id !== null ? (int) $log->subject_id : null,
                'summary' => $this->summaryFor($log),
                'createdAt' => $log->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    private function isPrivateForOther(AuditLog $log, User $viewer): bool
    {
        $payload = is_array($log->payload) ? $log->payload : [];
        $privateOwnerId = $payload['private_owner_id'] ?? null;
        if ($privateOwnerId === null && ($payload['visibility'] ?? null) === 'private') {
            $privateOwnerId = $payload['owner_id'] ?? $log->user_id;
        }

        return $privateOwnerId !== null && (int) $privateOwnerId !== (int) $viewer->id;
    }

    /** Human-readable Hungarian summary; never includes amounts/secrets. */
    private function summaryFor(AuditLog $log): string
    {
        $payload = is_array($log->payload) ? $log->payload : [];
        $target = isset($payload['target_name']) && is_string($payload['target_name'])
            ? ': '.$payload['target_name']
            : '';

        return match ($log->action) {
            'waitlist.approved' => 'Várólista-jelentkezés jóváhagyva, a család létrejött.',
            'waitlist.rejected' => 'Várólista-jelentkezés elutasítva.',
            'invitation.created' => 'Meghívó létrehozva.',
            'invitation.accepted' => 'Meghívó elfogadva, új tag csatlakozott.',
            'invitation.revoked' => 'Meghívó visszavonva.',
            'member.role_changed' => 'Tag szerepe megváltozott'.$target.'.',
            'member.removed' => 'Tag eltávolítva'.$target.'.',
            'sharing.changed' => 'Megosztási szabályok megváltoztak.',
            'attachment.uploaded' => 'Fájl feltöltve.',
            'attachment.deleted' => 'Fájl törölve.',
            'utility_document.linked' => 'Számladokumentum meglévő rezsitételhez kapcsolva.',
            'utility_document.unlinked' => 'Számladokumentum kapcsolása visszavonva.',
            'utility_bill.merged' => 'Duplikált rezsitétel összevonva.',
            'utility_bill.merge_undone' => 'Rezsi-összevonás visszavonva.',
            'business_document.uploaded' => 'Vállalkozási dokumentum feltöltve.',
            'business_document.deleted' => 'Vállalkozási dokumentum törölve.',
            default => 'Esemény rögzítve.',
        };
    }
}
