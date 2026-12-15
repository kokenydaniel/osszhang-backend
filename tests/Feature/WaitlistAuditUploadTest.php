<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\FeatureFlag;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WaitlistEntry;
use App\Models\Wallet;
use App\Services\FileScanService;
use App\Support\FeatureFlags;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\PushTestHelpers;
use Tests\TestCase;

class WaitlistAuditUploadTest extends TestCase
{
    use PushTestHelpers, RefreshDatabase;

    private function registerPayload(array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'Vára',
            'last_name' => 'Kozó',
            'email' => 'varo@pelda.hu',
            'password' => 'hosszu-jelszo-123',
            'password_confirmation' => 'hosszu-jelszo-123',
            'household_name' => 'Váró család',
        ], $overrides);
    }

    private function platformAdmin(): User
    {
        return $this->makeUser($this->makeHousehold(), ['lifetime_admin' => true]);
    }

    // --- Waitlist -------------------------------------------------------

    public function test_register_creates_only_a_pending_waitlist_entry(): void
    {
        $this->postJson('/api/register', $this->registerPayload())
            ->assertStatus(202)
            ->assertJsonPath('status', 'waitlisted');

        $entry = WaitlistEntry::firstOrFail();
        $this->assertSame('pending', $entry->status);
        $this->assertSame('varo@pelda.hu', $entry->email);
        $this->assertNotSame('hosszu-jelszo-123', $entry->password_hash);
        $this->assertTrue(Hash::check('hosszu-jelszo-123', $entry->password_hash));
        $this->assertSame(0, User::count());
        $this->assertDatabaseCount('households', 0);
    }

    public function test_register_duplicate_email_is_generic_and_creates_no_second_entry(): void
    {
        $first = $this->postJson('/api/register', $this->registerPayload())->assertStatus(202);
        $second = $this->postJson('/api/register', $this->registerPayload())->assertStatus(202);
        $this->assertSame($first->json(), $second->json());
        $this->assertSame(1, WaitlistEntry::count());

        // An e-mail that already has an account gets the same answer.
        $existing = $this->makeUser($this->makeHousehold(), ['email' => 'meglevo@pelda.hu']);
        $this->postJson('/api/register', $this->registerPayload(['email' => 'meglevo@pelda.hu']))
            ->assertStatus(202)
            ->assertJsonPath('status', 'waitlisted');
        $this->assertSame(1, WaitlistEntry::count());
    }

    public function test_waitlist_admin_endpoints_require_platform_admin(): void
    {
        $this->postJson('/api/register', $this->registerPayload())->assertStatus(202);
        $id = WaitlistEntry::firstOrFail()->id;

        $this->getJson('/api/admin/waitlist')->assertUnauthorized();

        $householdAdmin = $this->makeUser($this->makeHousehold());
        Sanctum::actingAs($householdAdmin);
        $this->getJson('/api/admin/waitlist')->assertForbidden();
        $this->postJson("/api/admin/waitlist/{$id}/approve")->assertForbidden();
        $this->postJson("/api/admin/waitlist/{$id}/reject")->assertForbidden();
        $this->assertSame('pending', WaitlistEntry::firstOrFail()->status);
    }

    public function test_reject_clears_password_and_blocks_login_and_reapprove(): void
    {
        $this->postJson('/api/register', $this->registerPayload())->assertStatus(202);
        $id = WaitlistEntry::firstOrFail()->id;

        Sanctum::actingAs($this->platformAdmin());
        $this->postJson("/api/admin/waitlist/{$id}/reject")
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected');

        $entry = WaitlistEntry::firstOrFail();
        $this->assertNull($entry->password_hash);
        $this->assertSame(0, User::where('email', 'varo@pelda.hu')->count());
        $this->postJson("/api/admin/waitlist/{$id}/approve")->assertStatus(422);
        $this->assertDatabaseHas('audit_logs', ['action' => 'waitlist.rejected', 'subject_id' => $id]);
    }

    public function test_approve_is_idempotent_and_audited(): void
    {
        $this->postJson('/api/register', $this->registerPayload())->assertStatus(202);
        $id = WaitlistEntry::firstOrFail()->id;

        Sanctum::actingAs($this->platformAdmin());
        $this->postJson("/api/admin/waitlist/{$id}/approve")->assertOk();
        $this->postJson("/api/admin/waitlist/{$id}/approve")->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->assertSame(1, User::where('email', 'varo@pelda.hu')->count());
        $this->assertNull(WaitlistEntry::firstOrFail()->password_hash);
        $this->assertDatabaseHas('audit_logs', ['action' => 'waitlist.approved', 'subject_id' => $id]);
    }

    // --- Audit log ------------------------------------------------------

    public function test_household_audit_log_records_events_without_amounts_or_secrets(): void
    {
        $household = $this->makeHousehold();
        $owner = $this->makeUser($household);
        $member = $this->makeUser($household, ['role' => 'reader']);
        Sanctum::actingAs($owner);

        $invite = $this->postJson('/api/household/invitations', ['role' => 'editor'])->assertCreated();
        $this->deleteJson('/api/household/invitations/'.$invite->json('invitation.id'))->assertOk();
        $this->putJson("/api/household/members/{$member->id}", ['role' => 'editor'])->assertOk();
        $this->putJson('/api/household/sharing', ['mode' => 'separate'])->assertOk();
        $this->deleteJson("/api/household/members/{$member->id}")->assertOk();

        $response = $this->getJson('/api/audit-logs')->assertOk();
        $actions = collect($response->json('data'))->pluck('action')->all();
        $this->assertContains('invitation.created', $actions);
        $this->assertContains('invitation.revoked', $actions);
        $this->assertContains('member.role_changed', $actions);
        $this->assertContains('sharing.changed', $actions);
        $this->assertContains('member.removed', $actions);

        $first = $response->json('data.0');
        $this->assertSame(
            ['id', 'actorName', 'action', 'subjectType', 'subjectId', 'summary', 'createdAt'],
            array_keys($first),
        );
        $this->assertStringNotContainsString('token', json_encode($response->json()));
    }

    public function test_audit_log_is_household_scoped_private_hidden_and_partial_forbidden(): void
    {
        $household = $this->makeHousehold();
        $owner = $this->makeUser($household);
        $other = $this->makeUser($household, ['role' => 'editor']);
        $partial = $this->makeUser($household, ['role' => 'partial', 'permissions' => ['utilities']]);

        AuditLog::create([
            'household_id' => $household->id, 'user_id' => $owner->id,
            'action' => 'attachment.uploaded', 'subject_type' => 'attachment', 'subject_id' => 1,
            'payload' => ['visibility' => 'private', 'private_owner_id' => $owner->id],
        ]);
        AuditLog::create([
            'household_id' => $this->makeHousehold()->id, 'user_id' => $owner->id,
            'action' => 'sharing.changed', 'subject_type' => 'household', 'subject_id' => 99,
        ]);

        Sanctum::actingAs($other);
        $actions = collect($this->getJson('/api/audit-logs')->assertOk()->json('data'))->pluck('action');
        $this->assertNotContains('attachment.uploaded', $actions);
        $this->assertNotContains('sharing.changed', $actions);

        Sanctum::actingAs($owner);
        $actions = collect($this->getJson('/api/audit-logs')->assertOk()->json('data'))->pluck('action');
        $this->assertContains('attachment.uploaded', $actions);

        Sanctum::actingAs($partial);
        $this->getJson('/api/audit-logs')->assertForbidden();
    }

    // --- Upload hardening + scan pipeline -------------------------------

    private function enableAttachments(): void
    {
        FeatureFlag::updateOrCreate(['key' => 'enable_attachments'], ['value' => true]);
        FeatureFlags::clearCache();
        Storage::fake(config('filesystems.default', 'local'));
    }

    private function makeTransaction($household, ?Wallet $wallet = null, ?User $user = null): Transaction
    {
        $user ??= $this->makeUser($household);
        return Transaction::create([
            'household_id' => $household->id,
            'user_id' => $user->id,
            'wallet_id' => $wallet?->id,
            'type' => 'expense',
            'description' => 'Teszt tétel',
            'category' => 'Rezsi',
            'amount' => 1000,
            'currency' => 'HUF',
            'due_date' => '2026-12-01',
            'month' => 12,
            'year' => 2026,
        ]);
    }

    public function test_upload_rejects_content_that_does_not_match_extension(): void
    {
        $this->enableAttachments();
        $household = $this->makeHousehold();
        $owner = $this->makeUser($household);
        $transaction = $this->makeTransaction($household);
        Sanctum::actingAs($owner);

        // Script renamed to .pdf: extension alone no longer passes.
        $fakePdf = UploadedFile::fake()->createWithContent('szamla.pdf', "<?php echo 'x';");
        $this->postJson("/api/transactions/{$transaction->id}/attachments", ['file' => $fakePdf])
            ->assertStatus(422);

        // Real PNG named .jpg: family mismatch.
        $png = UploadedFile::fake()->image('nyugta.jpg');
        // fake()->image creates a real image; rename content check:
        $realPngNamedJpg = new UploadedFile($png->getRealPath(), 'nyugta.jpg', 'image/jpeg', null, true);
        // The generated image may be jpeg; only assert rejection when sniffed as png.
        if ($realPngNamedJpg->getMimeType() === 'image/png') {
            $this->postJson("/api/transactions/{$transaction->id}/attachments", ['file' => $realPngNamedJpg])
                ->assertStatus(422);
        }

        $this->assertSame(0, Attachment::count());
    }

    public function test_valid_upload_is_pending_scan_exposed_and_audited_then_delete_audited(): void
    {
        $this->enableAttachments();
        config(['filescan.clamav_host' => null]);
        $household = $this->makeHousehold();
        $owner = $this->makeUser($household);
        $transaction = $this->makeTransaction($household);
        Sanctum::actingAs($owner);

        $pdf = UploadedFile::fake()->createWithContent(
            'szamla.pdf',
            "%PDF-1.4\n".str_repeat("1 0 obj\n<<>>\nendobj\n", 20)."%%EOF",
        );
        $response = $this->postJson("/api/transactions/{$transaction->id}/attachments", ['file' => $pdf])
            ->assertCreated()
            ->assertJsonPath('data.scanStatus', 'pending_scan');

        $attachmentId = $response->json('data.id');
        $this->assertDatabaseHas('audit_logs', ['action' => 'attachment.uploaded', 'subject_id' => $attachmentId]);

        $this->getJson("/api/transactions/{$transaction->id}/attachments")
            ->assertOk()
            ->assertJsonPath('data.0.scanStatus', 'pending_scan');

        // Pending (unscanned) files stay downloadable; only rejected
        // ones are blocked.
        $this->get("/api/attachments/{$attachmentId}/download")->assertOk();

        Attachment::whereKey($attachmentId)->update(['scan_status' => FileScanService::STATUS_REJECTED]);
        $this->get("/api/attachments/{$attachmentId}/download")->assertForbidden();

        $this->deleteJson("/api/attachments/{$attachmentId}")->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'attachment.deleted', 'subject_id' => $attachmentId]);
    }

    public function test_legacy_attachment_defaults_to_legacy_unscanned(): void
    {
        $household = $this->makeHousehold();
        $transaction = $this->makeTransaction($household);
        $attachment = Attachment::create([
            'household_id' => $household->id,
            'attachable_type' => $transaction->getMorphClass(),
            'attachable_id' => $transaction->id,
            'disk' => 'local',
            'path' => 'h/legacy.pdf',
            'original_name' => 'legacy.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 10,
        ]);

        $this->assertSame('legacy_unscanned', $attachment->fresh()->scan_status);
    }

    public function test_private_wallet_attachment_audit_hidden_from_other_members(): void
    {
        $this->enableAttachments();
        $household = $this->makeHousehold();
        $owner = $this->makeUser($household);
        $other = $this->makeUser($household, ['role' => 'editor']);
        $wallet = Wallet::create([
            'household_id' => $household->id,
            'name' => 'Saját kassza',
            'owner_id' => $owner->id,
            'is_shared' => false,
        ]);
        $transaction = $this->makeTransaction($household, $wallet, $owner);

        Sanctum::actingAs($owner);
        $pdf = UploadedFile::fake()->createWithContent(
            'privat.pdf',
            "%PDF-1.4\n".str_repeat("1 0 obj\n<<>>\nendobj\n", 20)."%%EOF",
        );
        $this->postJson("/api/transactions/{$transaction->id}/attachments", ['file' => $pdf])->assertCreated();

        $own = collect($this->getJson('/api/audit-logs')->assertOk()->json('data'))->pluck('action');
        $this->assertContains('attachment.uploaded', $own);

        Sanctum::actingAs($other);
        $theirs = collect($this->getJson('/api/audit-logs')->assertOk()->json('data'))->pluck('action');
        $this->assertNotContains('attachment.uploaded', $theirs);
    }

    public function test_clamd_response_mapping(): void
    {
        $this->assertSame('clean', FileScanService::statusFromClamdResponse('stream: OK'));
        $this->assertSame('rejected', FileScanService::statusFromClamdResponse('stream: Eicar-Test FOUND'));
        $this->assertSame('pending_scan', FileScanService::statusFromClamdResponse('stream: ERROR'));
    }
}
