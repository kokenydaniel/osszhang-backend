<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\Household;
use App\Models\User;
use App\Models\Utility;
use App\Models\UtilityBillMerge;
use App\Models\UtilityDocumentExtraction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\PushTestHelpers;
use Tests\TestCase;

class UtilityDuplicateMergeTest extends TestCase
{
    use PushTestHelpers, RefreshDatabase;

    /** @return array{0: Household, 1: User} */
    private function householdWithEditor(array $userOverrides = []): array
    {
        $household = $this->makeHousehold();
        $user = $this->makeUser($household, array_merge(['role' => 'editor'], $userOverrides));
        Sanctum::actingAs($user);

        return [$household, $user];
    }

    private function createBill(array $overrides = []): array
    {
        return $this->postJson('/api/utilities', array_merge([
            'type' => 'Gáz',
            'total' => 21493,
            'dueDate' => '2026-12-28',
        ], $overrides))->assertCreated()->json();
    }

    private function createService(): array
    {
        return $this->postJson('/api/utilities/services', [
            'name' => 'Gáz – otthon',
            'serviceType' => 'gas',
            'propertyLabel' => 'Otthon',
        ])->assertCreated()->json();
    }

    private function createMeter(string $name = 'Gázóra'): array
    {
        return $this->postJson('/api/meters', [
            'name' => $name,
            'unit' => 'm³',
            'location' => 'Otthon',
        ])->assertCreated()->json();
    }

    private function attachDocument(Household $household, User $user, int $billId, ?string $contentHash = null, bool $makePrimary = true): UtilityDocumentExtraction
    {
        $extraction = UtilityDocumentExtraction::create([
            'household_id' => $household->id,
            'user_id' => $user->id,
            'utility_id' => $billId,
            'status' => UtilityDocumentExtraction::STATUS_ATTACHED,
            'original_name' => 'szamla.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 1234,
            'scan_status' => 'clean',
            'content_hash' => $contentHash,
        ]);
        if ($makePrimary) {
            Utility::whereKey($billId)->update([
                'utility_document_extraction_id' => $extraction->id,
            ]);
        }
        $attachment = Attachment::create([
            'household_id' => $household->id,
            'uploaded_by' => $user->id,
            'attachable_type' => Utility::class,
            'attachable_id' => $billId,
            'disk' => 'local',
            'path' => 'utility-documents/szamla-'.$extraction->id.'.pdf',
            'original_name' => 'szamla.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 1234,
            'scan_status' => 'clean',
        ]);
        $extraction->update(['attachment_id' => $attachment->id]);

        return $extraction;
    }

    private function merge(int $keepId, int $duplicateId)
    {
        return $this->postJson('/api/utilities/'.$keepId.'/merge-duplicate', [
            'duplicateId' => $duplicateId,
            'confirm' => true,
        ]);
    }

    public function test_december_duplicate_merge_keeps_document_and_meter_and_transfers_payment(): void
    {
        [$household, $editor] = $this->householdWithEditor();
        $partner = $this->makeUser($household, ['role' => 'editor']);
        $service = $this->createService();
        $meter = $this->createMeter();

        // Kept bill: document attached, meter + service linked,
        // due Dec 28, still unpaid, only the default split.
        $keep = $this->createBill([
            'serviceId' => $service['id'],
            'meterId' => $meter['id'],
            'periodStart' => '2026-11-01',
            'periodEnd' => '2026-11-30',
            'advanceQuantity' => 195,
        ]);
        $extraction = $this->attachDocument($household, $editor, $keep['id']);

        // Duplicate: same bill entered by hand, already paid on
        // Dec 12 by the partner, with a recorded 60/40 split.
        $duplicate = $this->createBill([
            'dueDate' => '2026-12-20',
            'paidDate' => '2026-12-12',
            'paidByUserId' => $partner->id,
            'splitParticipants' => [
                ['userId' => $editor->id, 'percent' => 60],
                ['userId' => $partner->id, 'percent' => 40],
            ],
        ]);

        $response = $this->merge($keep['id'], $duplicate['id'])->assertOk()->json();

        $this->assertSame($duplicate['id'], $response['duplicateId']);
        $this->assertIsInt($response['mergeId']);
        $bill = $response['bill'];
        $this->assertSame($keep['id'], $bill['id']);
        // Kept bill wins: due date, document, meter, service, period.
        $this->assertSame('2026-12-28', $bill['dueDate']);
        $this->assertSame($extraction->id, $bill['documentExtractionId']);
        $this->assertSame($meter['id'], $bill['meterId']);
        $this->assertSame($service['id'], $bill['serviceId']);
        $this->assertSame('2026-11-01', $bill['periodStart']);
        // Payment and recorded distribution move over from the
        // paid duplicate.
        $this->assertSame('2026-12-12', $bill['paidDate']);
        $this->assertSame($partner->id, $bill['paidByUserId']);
        $this->assertSame([
            ['userId' => $editor->id, 'percent' => 60],
            ['userId' => $partner->id, 'percent' => 40],
        ], $bill['splitParticipants']);

        // One bill remains, counted once.
        $bills = $this->getJson('/api/utilities')->assertOk()->json('bills');
        $this->assertCount(1, $bills);
        $this->assertSame(21493.0, (float) $bills[0]['total']);
        $this->assertDatabaseMissing('utilities', ['id' => $duplicate['id']]);
        $this->assertSame($keep['id'], $extraction->fresh()->utility_id);

        // Merge record + audit, ids only in the audit payload.
        $merge = UtilityBillMerge::findOrFail($response['mergeId']);
        $this->assertNull($merge->undone_at);
        $this->assertNotSame('', $merge->encrypted_snapshot);
        $audit = AuditLog::where('action', 'utility_bill.merged')->firstOrFail();
        $this->assertSame($merge->id, $audit->payload['merge_id']);
        $this->assertSame($keep['id'], $audit->payload['keep_utility_id']);
        $this->assertSame($duplicate['id'], $audit->payload['duplicate_utility_id']);
        $this->assertArrayNotHasKey('total', $audit->payload);
        $this->assertArrayNotHasKey('amount', $audit->payload);
    }

    public function test_undo_restores_both_bills_exactly(): void
    {
        [$household, $editor] = $this->householdWithEditor();
        $partner = $this->makeUser($household, ['role' => 'editor']);
        $meter = $this->createMeter();

        $keep = $this->createBill(['meterId' => $meter['id']]);
        $extraction = $this->attachDocument($household, $editor, $keep['id']);
        $duplicate = $this->createBill([
            'dueDate' => '2026-12-20',
            'paidDate' => '2026-12-12',
            'paidByUserId' => $partner->id,
        ]);

        $mergeId = $this->merge($keep['id'], $duplicate['id'])->assertOk()->json('mergeId');

        $undone = $this->postJson('/api/utilities/merges/'.$mergeId.'/undo')
            ->assertOk()
            ->json();

        $this->assertSame($mergeId, $undone['mergeId']);
        // Kept bill is unpaid again, document and meter untouched.
        $this->assertSame($keep['id'], $undone['bill']['id']);
        $this->assertNull($undone['bill']['paidDate']);
        $this->assertNull($undone['bill']['paidByUserId']);
        $this->assertSame('2026-12-28', $undone['bill']['dueDate']);
        $this->assertSame($extraction->id, $undone['bill']['documentExtractionId']);
        $this->assertSame($meter['id'], $undone['bill']['meterId']);
        // Duplicate is back with its original id and payment.
        $this->assertSame($duplicate['id'], $undone['restoredBill']['id']);
        $this->assertSame('2026-12-20', $undone['restoredBill']['dueDate']);
        $this->assertSame('2026-12-12', $undone['restoredBill']['paidDate']);
        $this->assertSame($partner->id, $undone['restoredBill']['paidByUserId']);

        $bills = $this->getJson('/api/utilities')->assertOk()->json('bills');
        $this->assertCount(2, $bills);
        $this->assertSame($keep['id'], $extraction->fresh()->utility_id);
        $this->assertNotNull(UtilityBillMerge::findOrFail($mergeId)->undone_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'utility_bill.merge_undone']);

        // A second undo is refused.
        $this->postJson('/api/utilities/merges/'.$mergeId.'/undo')->assertUnprocessable();
        $this->assertCount(2, $this->getJson('/api/utilities')->assertOk()->json('bills'));
    }

    public function test_document_moves_from_duplicate_to_keep_and_back_on_undo(): void
    {
        [$household, $editor] = $this->householdWithEditor();

        $keep = $this->createBill();
        $duplicate = $this->createBill(['dueDate' => '2026-12-20']);
        $extraction = $this->attachDocument($household, $editor, $duplicate['id']);
        $attachment = Attachment::where('attachable_id', $duplicate['id'])->firstOrFail();

        $merged = $this->merge($keep['id'], $duplicate['id'])->assertOk()->json();
        $this->assertSame($extraction->id, $merged['bill']['documentExtractionId']);
        $this->assertSame($keep['id'], $extraction->fresh()->utility_id);
        $this->assertSame($keep['id'], $attachment->fresh()->attachable_id);

        $undone = $this->postJson('/api/utilities/merges/'.$merged['mergeId'].'/undo')
            ->assertOk()
            ->json();
        $this->assertNull($undone['bill']['documentExtractionId']);
        $this->assertSame($extraction->id, $undone['restoredBill']['documentExtractionId']);
        $this->assertSame($duplicate['id'], $extraction->fresh()->utility_id);
        $this->assertSame($duplicate['id'], $attachment->fresh()->attachable_id);
    }

    public function test_kept_bill_payment_and_split_win_when_both_are_recorded(): void
    {
        [$household, $editor] = $this->householdWithEditor();
        $partner = $this->makeUser($household, ['role' => 'editor']);

        $keep = $this->createBill([
            'paidDate' => '2026-12-10',
            'paidByUserId' => $editor->id,
            'splitParticipants' => [
                ['userId' => $editor->id, 'percent' => 50],
                ['userId' => $partner->id, 'percent' => 50],
            ],
        ]);
        $duplicate = $this->createBill([
            'paidDate' => '2026-12-12',
            'paidByUserId' => $partner->id,
            'splitParticipants' => [
                ['userId' => $editor->id, 'percent' => 60],
                ['userId' => $partner->id, 'percent' => 40],
            ],
        ]);

        $bill = $this->merge($keep['id'], $duplicate['id'])->assertOk()->json('bill');
        $this->assertSame('2026-12-10', $bill['paidDate']);
        $this->assertSame($editor->id, $bill['paidByUserId']);
        $this->assertSame([
            ['userId' => $editor->id, 'percent' => 50],
            ['userId' => $partner->id, 'percent' => 50],
        ], $bill['splitParticipants']);
    }

    public function test_merge_requires_explicit_confirmation(): void
    {
        $this->householdWithEditor();
        $keep = $this->createBill();
        $duplicate = $this->createBill();

        $this->postJson('/api/utilities/'.$keep['id'].'/merge-duplicate', [
            'duplicateId' => $duplicate['id'],
        ])->assertUnprocessable()->assertJsonValidationErrors('confirm');

        $this->postJson('/api/utilities/'.$keep['id'].'/merge-duplicate', [
            'duplicateId' => $duplicate['id'],
            'confirm' => false,
        ])->assertUnprocessable()->assertJsonValidationErrors('confirm');

        $this->postJson('/api/utilities/'.$keep['id'].'/merge-duplicate', [
            'confirm' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('duplicateId');

        $this->assertCount(2, $this->getJson('/api/utilities')->assertOk()->json('bills'));
        $this->assertSame(0, UtilityBillMerge::count());
    }

    public function test_partial_and_reader_cannot_merge_or_undo(): void
    {
        [$household] = $this->householdWithEditor();
        $keep = $this->createBill();
        $duplicate = $this->createBill();

        $partial = $this->makeUser($household, [
            'role' => 'partial', 'permissions' => ['utilities'],
        ]);
        Sanctum::actingAs($partial);
        $this->merge($keep['id'], $duplicate['id'])->assertForbidden();

        $reader = $this->makeUser($household, ['role' => 'reader']);
        Sanctum::actingAs($reader);
        $this->merge($keep['id'], $duplicate['id'])->assertForbidden();

        $editor = $this->makeUser($household, ['role' => 'editor']);
        Sanctum::actingAs($editor);
        $mergeId = $this->merge($keep['id'], $duplicate['id'])->assertOk()->json('mergeId');

        Sanctum::actingAs($partial);
        $this->postJson('/api/utilities/merges/'.$mergeId.'/undo')->assertForbidden();
        Sanctum::actingAs($reader);
        $this->postJson('/api/utilities/merges/'.$mergeId.'/undo')->assertForbidden();

        Sanctum::actingAs($editor);
        $this->postJson('/api/utilities/merges/'.$mergeId.'/undo')->assertOk();
    }

    public function test_other_household_bills_and_merges_are_not_reachable(): void
    {
        [$household] = $this->householdWithEditor();
        $keep = $this->createBill();
        $duplicate = $this->createBill();

        $otherHousehold = $this->makeHousehold();
        $otherUser = $this->makeUser($otherHousehold, ['role' => 'editor']);
        Sanctum::actingAs($otherUser);
        $otherBill = $this->createBill();

        // A duplicate from another household reads as not found.
        $editor = $this->makeUser($household, ['role' => 'editor']);
        Sanctum::actingAs($editor);
        $this->merge($keep['id'], $otherBill['id'])->assertNotFound();
        $this->assertDatabaseHas('utilities', ['id' => $otherBill['id']]);

        $mergeId = $this->merge($keep['id'], $duplicate['id'])->assertOk()->json('mergeId');

        Sanctum::actingAs($otherUser);
        $this->postJson('/api/utilities/merges/'.$mergeId.'/undo')->assertNotFound();
        $this->assertNull(UtilityBillMerge::findOrFail($mergeId)->undone_at);
    }

    public function test_different_amount_or_unrelated_bills_are_rejected(): void
    {
        $this->householdWithEditor();
        $keep = $this->createBill();
        $differentAmount = $this->createBill(['total' => 22000]);

        $this->merge($keep['id'], $differentAmount['id'])
            ->assertUnprocessable()
            ->assertJsonPath('message', fn ($message) => str_contains($message, 'azonos összegű'));

        // Same amount but a different type and no shared
        // service/meter: not plausibly the same bill.
        $unrelated = $this->createBill(['type' => 'Víz']);
        $this->merge($keep['id'], $unrelated['id'])->assertUnprocessable();

        $this->merge($keep['id'], $keep['id'])->assertUnprocessable();

        $this->assertCount(3, $this->getJson('/api/utilities')->assertOk()->json('bills'));
        $this->assertSame(0, UtilityBillMerge::count());
    }

    public function test_same_service_allows_merge_despite_different_type_label(): void
    {
        $this->householdWithEditor();
        $service = $this->createService();
        $keep = $this->createBill(['serviceId' => $service['id']]);
        $duplicate = $this->createBill([
            'type' => 'Gázszámla',
            'serviceId' => $service['id'],
        ]);

        $bill = $this->merge($keep['id'], $duplicate['id'])->assertOk()->json('bill');
        $this->assertSame('Gáz', $bill['type']);
        $this->assertSame($service['id'], $bill['serviceId']);
    }

    public function test_hidden_same_document_link_on_kept_bill_does_not_block_december_merge(): void
    {
        [$household, $editor] = $this->householdWithEditor();
        $partner = $this->makeUser($household, ['role' => 'editor']);
        $meter = $this->createMeter();

        // December scenario: the kept Dec 28 bill shows one attached
        // document, but an older extraction of the same PDF (first
        // attached without a meter, then again with the meter) is
        // still linked beside the primary one. The paid duplicate
        // has no document at all.
        $keep = $this->createBill(['meterId' => $meter['id']]);
        $hash = hash('sha256', 'same-december-pdf');
        $older = $this->attachDocument($household, $editor, $keep['id'], $hash);
        $primary = $this->attachDocument($household, $editor, $keep['id'], $hash);
        $duplicate = $this->createBill([
            'dueDate' => '2026-12-30',
            'paidDate' => '2026-12-12',
            'paidByUserId' => $partner->id,
        ]);

        // Display and merge check agree: one document, two links.
        $listed = collect($this->getJson('/api/utilities')->assertOk()->json('bills'))
            ->firstWhere('id', $keep['id']);
        $this->assertSame($primary->id, $listed['documentExtractionId']);
        $this->assertSame([$older->id, $primary->id], $listed['documentExtractionIds']);
        $this->assertSame(1, $listed['documentCount']);

        $merged = $this->merge($keep['id'], $duplicate['id'])->assertOk()->json();
        $this->assertSame('2026-12-12', $merged['bill']['paidDate']);
        $this->assertSame($primary->id, $merged['bill']['documentExtractionId']);
        $this->assertSame(1, $merged['bill']['documentCount']);
        $this->assertSame($keep['id'], $older->fresh()->utility_id);
        $this->assertSame($keep['id'], $primary->fresh()->utility_id);
        $this->assertCount(1, $this->getJson('/api/utilities')->assertOk()->json('bills'));

        $undone = $this->postJson('/api/utilities/merges/'.$merged['mergeId'].'/undo')
            ->assertOk()->json();
        $this->assertSame($duplicate['id'], $undone['restoredBill']['id']);
        $this->assertSame(0, $undone['restoredBill']['documentCount']);
        $this->assertSame($keep['id'], $older->fresh()->utility_id);
        $this->assertSame($keep['id'], $primary->fresh()->utility_id);
    }

    public function test_different_documents_on_both_bills_are_preserved_and_undo_restores_them(): void
    {
        [$household, $editor] = $this->householdWithEditor();

        $keep = $this->createBill();
        $keepDocument = $this->attachDocument(
            $household, $editor, $keep['id'], hash('sha256', 'keep-pdf'),
        );
        $duplicate = $this->createBill([
            'dueDate' => '2026-12-30',
            'paidDate' => '2026-12-12',
        ]);
        // Hidden link only: extraction points at the duplicate, but
        // it is not the duplicate's primary document column.
        $duplicateDocument = $this->attachDocument(
            $household, $editor, $duplicate['id'], hash('sha256', 'duplicate-pdf'), makePrimary: false,
        );

        $listed = collect($this->getJson('/api/utilities')->assertOk()->json('bills'))
            ->keyBy('id');
        $this->assertSame(1, $listed[$keep['id']]['documentCount']);
        $this->assertSame(1, $listed[$duplicate['id']]['documentCount']);
        $this->assertSame($duplicateDocument->id, $listed[$duplicate['id']]['documentExtractionId']);

        $merged = $this->merge($keep['id'], $duplicate['id'])->assertOk()->json();
        $this->assertSame($keepDocument->id, $merged['bill']['documentExtractionId']);
        $this->assertSame(2, $merged['bill']['documentCount']);
        $this->assertSame(
            [$keepDocument->id, $duplicateDocument->id],
            $merged['bill']['documentExtractionIds'],
        );
        $this->assertSame($keep['id'], $keepDocument->fresh()->utility_id);
        $this->assertSame($keep['id'], $duplicateDocument->fresh()->utility_id);
        $this->assertSame(
            2,
            Attachment::where('attachable_id', $keep['id'])->count(),
        );

        $undone = $this->postJson('/api/utilities/merges/'.$merged['mergeId'].'/undo')
            ->assertOk()->json();
        $this->assertSame(1, $undone['bill']['documentCount']);
        $this->assertSame(1, $undone['restoredBill']['documentCount']);
        $this->assertSame($keep['id'], $keepDocument->fresh()->utility_id);
        $this->assertSame($duplicate['id'], $duplicateDocument->fresh()->utility_id);
        $this->assertSame(
            1,
            Attachment::where('attachable_id', $duplicate['id'])->count(),
        );
    }

    public function test_conflicting_meter_is_rejected_with_visible_message(): void
    {
        $this->householdWithEditor();
        $meterA = $this->createMeter('Gázóra otthon');
        $meterB = $this->createMeter('Gázóra nyaraló');
        $keepMeter = $this->createBill(['meterId' => $meterA['id']]);
        $duplicateMeter = $this->createBill(['meterId' => $meterB['id']]);

        $this->merge($keepMeter['id'], $duplicateMeter['id'])
            ->assertUnprocessable()
            ->assertJsonPath('message', fn ($message) => str_contains($message, 'különböző órához'));

        $this->assertSame(0, UtilityBillMerge::count());
        $this->assertCount(2, $this->getJson('/api/utilities')->assertOk()->json('bills'));
    }

    public function test_undo_refuses_to_overwrite_edits_made_after_the_merge(): void
    {
        $this->householdWithEditor();
        $keep = $this->createBill();
        $duplicate = $this->createBill([
            'paidDate' => '2026-12-12',
        ]);

        $mergeId = $this->merge($keep['id'], $duplicate['id'])->assertOk()->json('mergeId');

        // The kept bill is edited after the merge.
        $this->putJson('/api/utilities/'.$keep['id'], [
            'paidDate' => '2026-12-15',
        ])->assertOk();

        $this->postJson('/api/utilities/merges/'.$mergeId.'/undo')
            ->assertUnprocessable()
            ->assertJsonPath('message', fn ($message) => str_contains($message, 'megváltozott'));

        // Nothing was restored or overwritten.
        $bills = $this->getJson('/api/utilities')->assertOk()->json('bills');
        $this->assertCount(1, $bills);
        $this->assertSame('2026-12-15', $bills[0]['paidDate']);
        $this->assertNull(UtilityBillMerge::findOrFail($mergeId)->undone_at);
    }
}
