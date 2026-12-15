<?php

namespace Tests\Feature;

use App\Integrations\OpenAI\OpenAiChatClient;
use App\Models\AiReceiptExtraction;
use App\Models\AiTokenUsageEvent;
use App\Models\Attachment;
use App\Models\FeatureFlag;
use App\Models\Household;
use App\Models\LedgerEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Support\FeatureFlags;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\PushTestHelpers;
use Tests\TestCase;

class AiReceiptTest extends TestCase
{
    use PushTestHelpers, RefreshDatabase;

    private object $fakeClient;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.default', 'local'));
        config([
            'openai.api_key' => 'test-key',
            'openai.receipt_model' => 'gpt-6-luna',
            'openai.receipt_monthly_limit' => 100,
            'filescan.clamav_host' => null,
        ]);
        $this->fakeClient = new class extends OpenAiChatClient
        {
            public int $calls = 0;

            public ?string $lastPrompt = null;

            public array $lastOptions = [];

            public bool $throw = false;

            public array $content = [];

            public function chatJsonWithImage(string $prompt, string $imageDataUri, array $options = []): array
            {
                $this->calls++;
                $this->lastPrompt = $prompt;
                $this->lastOptions = $options;
                if ($this->throw) {
                    throw new \RuntimeException('model unavailable');
                }

                return [
                    'content' => $this->content,
                    'model' => (string) ($options['model'] ?? 'gpt-6-luna'),
                    'usage' => [
                        'prompt_tokens' => 1000,
                        'completion_tokens' => 100,
                        'total_tokens' => 1100,
                        'cached_tokens' => 0,
                        'reasoning_tokens' => 0,
                    ],
                ];
            }
        };
        $this->app->instance(OpenAiChatClient::class, $this->fakeClient);
    }

    /** @return array{0: Household, 1: User} */
    private function householdWithEditor(array $householdOverrides = [], array $userOverrides = []): array
    {
        $household = $this->makeHousehold(array_merge(['categories' => ['Élelmiszer', 'Rezsi']], $householdOverrides));
        $user = $this->makeUser($household, $userOverrides);
        Sanctum::actingAs($user);

        return [$household, $user];
    }

    private function receiptContent(array $overrides = []): array
    {
        return array_merge([
            'merchant' => 'Teszt Bolt',
            'date' => now()->subDay()->format('Y-m-d'),
            'amount' => 12990,
            'currency' => 'HUF',
            'categoryName' => 'elelmiszer',
            'confidence' => ['merchant' => 0.95, 'date' => 0.5, 'amount' => 0.99, 'category' => 0.6],
        ], $overrides);
    }

    private function extract()
    {
        return $this->postJson('/api/ai/receipts/extract', [
            'image' => UploadedFile::fake()->image('nyugta.jpg', 800, 1200),
        ]);
    }

    private function makeTransaction(Household $household, User $user, array $overrides = []): Transaction
    {
        return Transaction::create(array_merge([
            'household_id' => $household->id,
            'user_id' => $user->id,
            'type' => 'expense',
            'description' => 'Bevásárlás',
            'category' => 'Élelmiszer',
            'amount' => 5000,
            'currency' => 'HUF',
            'due_date' => now()->format('Y-m-d'),
            'paid_date' => now()->format('Y-m-d'),
        ], $overrides));
    }

    public function test_extract_returns_fields_uncertain_duplicate_usage_and_records_tokens(): void
    {
        [$household, $user] = $this->householdWithEditor();
        // Existing same-amount item yesterday -> duplicate warning.
        $this->makeTransaction($household, $user, [
            'description' => 'Teszt Bolt',
            'amount' => 12990,
            'paid_date' => now()->subDay()->format('Y-m-d'),
            'due_date' => now()->subDay()->format('Y-m-d'),
        ]);
        $this->fakeClient->content = $this->receiptContent();

        $response = $this->extract()->assertOk()
            ->assertJsonPath('merchant', 'Teszt Bolt')
            ->assertJsonPath('date', now()->subDay()->format('Y-m-d'))
            ->assertJsonPath('amount', 12990)
            ->assertJsonPath('currency', 'HUF')
            ->assertJsonPath('categoryName', 'Élelmiszer')
            ->assertJsonPath('categoryId', null)
            ->assertJsonPath('uncertainFields', ['date', 'category'])
            ->assertJsonPath('duplicate.exists', true)
            ->assertJsonPath('duplicate.matchedAmount', 12990)
            ->assertJsonPath('usage.used', 1)
            ->assertJsonPath('usage.limit', 100)
            ->assertJsonPath('usage.remaining', 99)
            ->assertJsonPath('model', 'gpt-6-luna')
            ->assertJsonPath('attachment.pending', true);

        $this->assertNotEmpty($response->json('receiptId'));
        $this->assertSame('gpt-6-luna', $this->fakeClient->lastOptions['model']);
        // gpt-6-luna rejects custom temperature; it must not be sent.
        $this->assertArrayNotHasKey('temperature', $this->fakeClient->lastOptions);
        $this->assertStringContainsString('hagyd figyelmen kívül', $this->fakeClient->lastPrompt);

        $event = AiTokenUsageEvent::where('feature', 'receipt')->firstOrFail();
        $this->assertSame('gpt-6-luna', $event->model);
        $this->assertEqualsWithDelta(0.00015, (float) $event->cost_usd, 0.0000001);

        $this->getJson('/api/ai/receipts/usage')->assertOk()
            ->assertJsonPath('used', 1)
            ->assertJsonPath('limit', 100)
            ->assertJsonPath('remaining', 99)
            ->assertJsonPath('model', 'gpt-6-luna')
            ->assertJsonPath('configured', true);
    }

    public function test_no_duplicate_when_amount_differs(): void
    {
        [$household, $user] = $this->householdWithEditor();
        $this->makeTransaction($household, $user, ['amount' => 1111]);
        $this->fakeClient->content = $this->receiptContent([
            'confidence' => ['merchant' => 1, 'date' => 1, 'amount' => 1, 'category' => 1],
        ]);

        $this->extract()->assertOk()
            ->assertJsonPath('duplicate.exists', false)
            ->assertJsonPath('uncertainFields', []);
    }

    public function test_monthly_limit_exceeded_returns_429_with_usage_and_does_not_call_model(): void
    {
        config(['openai.receipt_monthly_limit' => 1]);
        [$household, $user] = $this->householdWithEditor();
        AiReceiptExtraction::create([
            'household_id' => $household->id,
            'user_id' => $user->id,
            'status' => AiReceiptExtraction::STATUS_SUCCEEDED,
        ]);
        $this->fakeClient->content = $this->receiptContent();

        $this->extract()->assertStatus(429)
            ->assertJsonPath('code', 'AI_RECEIPT_MONTHLY_LIMIT_EXCEEDED')
            ->assertJsonPath('usage.used', 1)
            ->assertJsonPath('usage.limit', 1)
            ->assertJsonPath('usage.remaining', 0);
        $this->assertSame(0, $this->fakeClient->calls);
    }

    public function test_reader_and_partial_are_forbidden(): void
    {
        foreach (['reader', 'partial'] as $role) {
            $this->householdWithEditor([], ['role' => $role]);
            $this->fakeClient->content = $this->receiptContent();
            $this->extract()->assertForbidden();
            $this->getJson('/api/ai/receipts/usage')->assertForbidden();
        }
        $this->assertSame(0, $this->fakeClient->calls);
        $this->assertSame(0, AiReceiptExtraction::count());
    }

    public function test_missing_api_key_is_honest_503_and_not_counted(): void
    {
        config(['openai.api_key' => null]);
        $this->householdWithEditor();

        $this->getJson('/api/ai/receipts/usage')->assertOk()
            ->assertJsonPath('configured', false)
            ->assertJsonPath('used', 0);

        $this->extract()->assertStatus(503)
            ->assertJsonPath('message', 'Az AI nyugta nincs beállítva.');
        $this->assertSame(0, $this->fakeClient->calls);
        $this->assertSame(0, AiReceiptExtraction::count());
    }

    public function test_model_error_is_502_and_attempt_counts_toward_limit(): void
    {
        $this->householdWithEditor();
        $this->fakeClient->throw = true;

        $this->extract()->assertStatus(502);
        $receipt = AiReceiptExtraction::firstOrFail();
        $this->assertSame(AiReceiptExtraction::STATUS_FAILED, $receipt->status);
        $this->assertNull($receipt->path);

        $this->getJson('/api/ai/receipts/usage')->assertOk()->assertJsonPath('used', 1);
    }

    public function test_non_image_upload_is_rejected(): void
    {
        $this->householdWithEditor();
        $this->postJson('/api/ai/receipts/extract', [
            'image' => UploadedFile::fake()->createWithContent('nyugta.pdf', "%PDF-1.4\n%%EOF"),
        ])->assertStatus(422);
        $this->assertSame(0, AiReceiptExtraction::count());
    }

    public function test_attach_links_image_to_transaction_idempotently_and_is_household_isolated(): void
    {
        FeatureFlag::updateOrCreate(['key' => 'enable_attachments'], ['value' => true]);
        FeatureFlags::clearCache();
        [$household, $user] = $this->householdWithEditor();
        $transaction = $this->makeTransaction($household, $user);
        $otherTransaction = $this->makeTransaction($household, $user, ['description' => 'Másik']);
        $this->fakeClient->content = $this->receiptContent();

        $receiptId = $this->extract()->assertOk()->json('receiptId');

        // Another household cannot see or attach this receipt.
        $otherHousehold = $this->makeHousehold();
        $otherUser = $this->makeUser($otherHousehold);
        Sanctum::actingAs($otherUser);
        $this->postJson("/api/ai/receipts/{$receiptId}/attach", ['transactionId' => $transaction->id])
            ->assertNotFound();

        Sanctum::actingAs($user);
        $attach = $this->postJson("/api/ai/receipts/{$receiptId}/attach", ['transactionId' => $transaction->id])
            ->assertOk()
            ->assertJsonPath('attachedTo.type', 'transaction')
            ->assertJsonPath('attachedTo.id', $transaction->id);
        $attachmentId = $attach->json('attachment.id');
        $this->assertNotEmpty($attachmentId);
        $this->assertSame(1, Attachment::count());

        // Idempotent for the same target, conflict for a different one.
        $this->postJson("/api/ai/receipts/{$receiptId}/attach", ['transactionId' => $transaction->id])
            ->assertOk()->assertJsonPath('attachment.id', $attachmentId);
        $this->assertSame(1, Attachment::count());
        $this->postJson("/api/ai/receipts/{$receiptId}/attach", ['transactionId' => $otherTransaction->id])
            ->assertStatus(409);

        // The image now shows in the existing attachment list.
        $this->getJson("/api/transactions/{$transaction->id}/attachments")->assertOk()
            ->assertJsonPath('data.0.id', $attachmentId);
    }

    public function test_attach_to_ledger_entry_and_rejects_foreign_transaction(): void
    {
        [$household, $user] = $this->householdWithEditor();
        $transaction = $this->makeTransaction($household, $user);
        $entry = LedgerEntry::create([
            'transaction_id' => $transaction->id,
            'date' => now()->format('Y-m-d'),
            'amount' => 12990,
            'reason' => 'Teszt Bolt',
        ]);
        $this->fakeClient->content = $this->receiptContent();
        $receiptId = $this->extract()->assertOk()->json('receiptId');

        $foreignHousehold = $this->makeHousehold();
        $foreignUser = $this->makeUser($foreignHousehold);
        $foreignTransaction = $this->makeTransaction($foreignHousehold, $foreignUser);
        $this->postJson("/api/ai/receipts/{$receiptId}/attach", ['transactionId' => $foreignTransaction->id])
            ->assertNotFound();

        $this->postJson("/api/ai/receipts/{$receiptId}/attach", ['ledgerEntryId' => $entry->id])
            ->assertOk()
            ->assertJsonPath('attachedTo.type', 'ledgerEntry')
            ->assertJsonPath('attachedTo.id', $entry->id);
        $this->assertDatabaseHas('attachments', [
            'attachable_type' => $entry->getMorphClass(),
            'attachable_id' => $entry->id,
            'household_id' => $household->id,
        ]);
    }
}
