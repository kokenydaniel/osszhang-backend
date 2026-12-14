<?php

namespace Tests\Feature;

use App\Models\BankConnection;
use App\Models\Household;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Bank\BankSyncService;
use App\Services\Bank\EnableBankingClient;
use App\Services\Bank\EnableBankingException;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\PushTestHelpers;
use Tests\TestCase;

class BankSyncTest extends TestCase
{
    use PushTestHelpers, RefreshDatabase;

    private string $privateKeyPem;

    private string $publicKeyPem;

    /** Amount the fake bank currently reports (HUF, ITAV). */
    private string $bankAmount = '123456.78';

    /** @var array<int, array{method: string, url: string, data: array, authorization: ?string}> */
    private array $ebRequests = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPush();

        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        $privateKeyPem = '';
        openssl_pkey_export($key, $privateKeyPem);
        $this->privateKeyPem = $privateKeyPem;
        $this->publicKeyPem = openssl_pkey_get_details($key)['key'];

        config([
            'enable_banking.enabled' => true,
            'enable_banking.app_id' => 'test-app-id',
            'enable_banking.private_key' => $this->privateKeyPem,
            'enable_banking.base_url' => 'https://api.enablebanking.com',
            'enable_banking.redirect_url' => 'https://osszhang.vercel.app/bank/callback',
            'enable_banking.frontend_url' => 'https://osszhang.vercel.app',
            'enable_banking.consent_days' => 180,
            'services.cron.secret' => 'test-cron-secret',
        ]);

        $this->fakeEnableBanking();
    }

    private function fakeEnableBanking(): void
    {
        $this->ebRequests = [];

        Http::fake(function (HttpRequest $request) {
            $this->ebRequests[] = [
                'method' => $request->method(),
                'url' => $request->url(),
                'data' => $request->data(),
                'authorization' => $request->header('Authorization')[0] ?? null,
            ];

            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                $request->method() === 'GET' && $path === '/aspsps' => Http::response([
                    'aspsps' => [
                        ['name' => 'Példa Bank', 'country' => 'HU', 'maximum_consent_validity' => 180 * 86400],
                        ['name' => 'Másik Bank', 'country' => 'HU', 'maximum_consent_validity' => 90 * 86400],
                        ['name' => 'Harmadik Bank', 'country' => 'HU'],
                        ['name' => 'Negyedik Bank', 'country' => 'HU'],
                        ['name' => 'Ötödik Bank', 'country' => 'HU'],
                        ['name' => 'Hatodik Bank', 'country' => 'HU'],
                        ['name' => 'Példa Bank', 'country' => 'DE'],
                    ],
                ]),
                $request->method() === 'POST' && $path === '/auth' => Http::response([
                    'url' => 'https://bank.example.com/consent?x=1',
                ]),
                $request->method() === 'POST' && $path === '/sessions' => Http::response([
                    'session_id' => 'session-secret-1',
                    'accounts' => [
                        ['uid' => 'eur-account-uid', 'currency' => 'EUR'],
                        ['uid' => 'huf-account-uid', 'currency' => 'HUF'],
                    ],
                    'access' => [
                        'valid_until' => CarbonImmutable::now('UTC')->addDays(170)->toIso8601String(),
                    ],
                ]),
                $request->method() === 'GET' && str_ends_with($path, '/balances') => Http::response([
                    'balances' => [
                        ['balance_amount' => ['amount' => '999.00', 'currency' => 'EUR'], 'balance_type' => 'ITAV', 'reference_date' => '2026-12-14'],
                        ['balance_amount' => ['amount' => '111111.11', 'currency' => 'HUF'], 'balance_type' => 'XPCD', 'reference_date' => '2026-12-14'],
                        ['balance_amount' => ['amount' => '222222.22', 'currency' => 'HUF'], 'balance_type' => 'CLAV', 'reference_date' => '2026-12-14'],
                        ['balance_amount' => ['amount' => $this->bankAmount, 'currency' => 'HUF'], 'balance_type' => 'ITAV', 'reference_date' => '2026-12-14'],
                    ],
                ]),
                $request->method() === 'DELETE' && str_starts_with($path, '/sessions/') => Http::response([], 204),
                default => Http::response(['error' => 'unexpected'], 404),
            };
        });
    }

    private function sharedWallet(Household $household): Wallet
    {
        return Wallet::query()
            ->where('household_id', $household->id)
            ->where('is_shared', true)
            ->firstOrFail();
    }

    /** Drive auth -> callback for the user; returns the callback response data. */
    private function connect(User $user): array
    {
        Sanctum::actingAs($user);

        $auth = $this->postJson('/api/bank/auth', ['aspsp_name' => 'Példa Bank'])
            ->assertOk()
            ->json('data');

        return $this->postJson('/api/bank/callback', [
            'code' => 'callback-code-1',
            'state' => $auth['state'],
        ])->assertOk()->json('data');
    }

    public function test_not_configured_status_and_structured_503s(): void
    {
        config([
            'enable_banking.app_id' => null,
            'enable_banking.private_key' => null,
        ]);
        $user = $this->makeUser($this->makeHousehold());
        Sanctum::actingAs($user);

        $this->getJson('/api/bank/status')
            ->assertOk()
            ->assertJsonPath('data.configured', false)
            ->assertJsonPath('data.status', 'not_configured')
            ->assertJsonPath('data.redirect_url', 'https://osszhang.vercel.app/bank/callback')
            ->assertJsonPath('data.connection', null)
            ->assertJsonStructure(['data' => ['setup_steps']]);

        $this->getJson('/api/bank/aspsps')
            ->assertStatus(503)
            ->assertJsonPath('code', 'bank_not_configured');
        $this->postJson('/api/bank/auth', ['aspsp_name' => 'Példa Bank'])
            ->assertStatus(503)
            ->assertJsonPath('error_code', 'bank_not_configured');
        $this->postJson('/api/bank/sync')
            ->assertStatus(503)
            ->assertJsonPath('code', 'bank_not_configured');
    }

    public function test_jwt_header_claims_and_signature(): void
    {
        $client = app(EnableBankingClient::class);
        $jwt = $client->jwt(1_700_000_000);
        [$headerB64, $claimsB64, $signatureB64] = explode('.', $jwt);

        $decode = fn (string $part) => json_decode(
            base64_decode(strtr($part, '-_', '+/')),
            true,
        );

        $this->assertSame(
            ['typ' => 'JWT', 'alg' => 'RS256', 'kid' => 'test-app-id'],
            $decode($headerB64),
        );
        $claims = $decode($claimsB64);
        $this->assertSame('enablebanking.com', $claims['iss']);
        $this->assertSame('api.enablebanking.com', $claims['aud']);
        $this->assertSame(1_700_000_000, $claims['iat']);
        $this->assertLessThanOrEqual(3600, $claims['exp'] - $claims['iat']);

        $signature = base64_decode(strtr($signatureB64, '-_', '+/'));
        $this->assertSame(1, openssl_verify(
            $headerB64.'.'.$claimsB64,
            $signature,
            $this->publicKeyPem,
            OPENSSL_ALGO_SHA256,
        ));

        // Single-line secret storage with literal \n escapes also works.
        config(['enable_banking.private_key' => str_replace("\n", '\\n', $this->privateKeyPem)]);
        $this->assertTrue((new EnableBankingClient)->isConfigured());
    }

    public function test_aspsps_include_all_hungarian_personal_banks(): void
    {
        $user = $this->makeUser($this->makeHousehold());
        Sanctum::actingAs($user);

        $names = collect($this->getJson('/api/bank/aspsps')->assertOk()->json('data'))
            ->pluck('name')
            ->all();

        $this->assertSame(
            ['Példa Bank', 'Másik Bank', 'Harmadik Bank', 'Negyedik Bank', 'Ötödik Bank', 'Hatodik Bank'],
            $names,
        );
    }

    public function test_auth_callback_sync_flow_updates_effective_balance(): void
    {
        $household = $this->makeHousehold();
        $user = $this->makeUser($household);
        $wallet = $this->sharedWallet($household);
        $wallet->update(['manual_balance' => 1000]);

        Sanctum::actingAs($user);
        $auth = $this->postJson('/api/bank/auth', ['aspsp_name' => 'Példa Bank'])
            ->assertOk()
            ->assertJsonPath('data.url', 'https://bank.example.com/consent?x=1')
            ->json('data');

        // The upstream auth request is balances-only with our redirect.
        $authRequest = collect($this->ebRequests)->firstWhere('method', 'POST');
        $this->assertStringStartsWith('Bearer ', (string) $authRequest['authorization']);
        $this->assertTrue($authRequest['data']['access']['balances']);
        $this->assertFalse($authRequest['data']['access']['transactions']);
        $this->assertSame('personal', $authRequest['data']['psu_type']);
        $this->assertSame(
            'https://osszhang.vercel.app/bank/callback',
            $authRequest['data']['redirect_url'],
        );
        $this->assertSame($auth['state'], $authRequest['data']['state']);

        $callback = $this->postJson('/api/bank/callback', [
            'code' => 'callback-code-1',
            'state' => $auth['state'],
        ])->assertOk();

        $callback
            ->assertJsonPath('data.status', 'connected')
            ->assertJsonPath('data.sync_error', null)
            ->assertJsonPath('data.connection.aspsp_name', 'Példa Bank')
            ->assertJsonPath('data.connection.last_balance_amount', 123456.78)
            ->assertJsonPath('data.connection.balance_source', 'bank')
            ->assertJsonPath('data.connection.manual_override', false)
            ->assertJsonPath('data.wallet.manual_balance', 123456.78);

        // Bank identifiers never appear in API output...
        $this->assertStringNotContainsString('session-secret-1', $callback->getContent());
        $this->assertStringNotContainsString('huf-account-uid', $callback->getContent());

        // ...and are encrypted at rest. The HUF account was picked.
        $raw = DB::table('bank_connections')->first();
        $this->assertNotSame('session-secret-1', $raw->session_id);
        $this->assertNotSame('huf-account-uid', $raw->account_uid);
        $connection = BankConnection::firstOrFail();
        $this->assertSame('huf-account-uid', $connection->account_uid);
        $this->assertSame('HUF', $connection->account_currency);
        $this->assertNotNull($connection->consent_valid_until);

        $balanceUrls = collect($this->ebRequests)
            ->filter(fn ($r) => str_ends_with((string) parse_url($r['url'], PHP_URL_PATH), '/balances'))
            ->pluck('url');
        $this->assertTrue($balanceUrls->every(
            fn ($url) => str_contains($url, '/accounts/huf-account-uid/balances'),
        ));

        $wallet->refresh();
        $this->assertSame(123456.78, (float) $wallet->manual_balance);
        $this->assertSame(123456.78, (float) $wallet->bank_balance);
        $this->assertSame('bank', $wallet->balance_source);
        $this->assertFalse((bool) $wallet->manual_override);
        $this->assertNotNull($wallet->bank_balance_synced_at);

        // State is single-use: replaying the callback fails.
        $this->postJson('/api/bank/callback', [
            'code' => 'callback-code-1',
            'state' => $auth['state'],
        ])->assertStatus(422)->assertJsonPath('code', 'bank_invalid_state');
    }

    public function test_manual_override_is_preserved_across_syncs(): void
    {
        $household = $this->makeHousehold();
        $user = $this->makeUser($household);
        $wallet = $this->sharedWallet($household);
        $this->connect($user);

        // Manual edit pins the figure.
        $this->putJson("/api/wallets/{$wallet->id}/manual-balance", [
            'manual_balance' => 999,
        ])->assertOk()
            ->assertJsonPath('manual_balance', 999)
            ->assertJsonPath('balance_source', 'manual')
            ->assertJsonPath('manual_override', true);

        // Sync refreshes the bank cache but not the effective balance.
        $this->bankAmount = '200000.00';
        $this->postJson('/api/bank/sync')->assertOk()
            ->assertJsonPath('data.connection.last_balance_amount', 200000)
            ->assertJsonPath('data.connection.manual_override', true)
            ->assertJsonPath('data.wallet.manual_balance', 999)
            ->assertJsonPath('data.wallet.bank_balance', 200000);

        // Turning the override off applies the last bank balance at once.
        $this->postJson('/api/bank/manual-override', ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.connection.manual_override', false)
            ->assertJsonPath('data.wallet.manual_balance', 200000)
            ->assertJsonPath('data.wallet.balance_source', 'bank');

        // And syncs move the effective balance again.
        $this->bankAmount = '210000.50';
        $this->postJson('/api/bank/sync')->assertOk()
            ->assertJsonPath('data.wallet.manual_balance', 210000.5);
    }

    public function test_disconnect_revokes_session_and_keeps_balance_manual(): void
    {
        $household = $this->makeHousehold();
        $user = $this->makeUser($household);
        $wallet = $this->sharedWallet($household);
        $this->connect($user);

        $this->deleteJson('/api/bank/connection')->assertOk()
            ->assertJsonPath('data.status', 'not_connected')
            ->assertJsonPath('data.connection.status', 'disconnected');

        $this->assertTrue(collect($this->ebRequests)->contains(
            fn ($r) => $r['method'] === 'DELETE'
                && str_contains($r['url'], '/sessions/session-secret-1'),
        ));

        $connection = BankConnection::firstOrFail();
        $this->assertNull($connection->session_id);
        $this->assertNull($connection->account_uid);
        $this->assertNull($connection->consent_valid_until);

        $wallet->refresh();
        $this->assertSame(123456.78, (float) $wallet->manual_balance);
        $this->assertSame('manual', $wallet->balance_source);
        $this->assertFalse((bool) $wallet->manual_override);

        // Syncing a disconnected household is a structured conflict.
        $this->postJson('/api/bank/sync')
            ->assertStatus(409)
            ->assertJsonPath('code', 'bank_not_connected');
    }

    public function test_household_isolation(): void
    {
        $householdA = $this->makeHousehold();
        $userA = $this->makeUser($householdA);
        $walletA = $this->sharedWallet($householdA);
        $this->connect($userA);

        $householdB = $this->makeHousehold();
        $userB = $this->makeUser($householdB);
        Sanctum::actingAs($userB);

        $this->getJson('/api/bank/status')->assertOk()
            ->assertJsonPath('data.status', 'not_connected')
            ->assertJsonPath('data.connection', null);
        $this->postJson('/api/bank/sync')->assertStatus(409);
        $this->postJson('/api/bank/manual-override', ['enabled' => true])
            ->assertStatus(409);

        // Another household's wallet can never become the bank wallet.
        $this->postJson('/api/bank/auth', [
            'aspsp_name' => 'Példa Bank',
            'wallet_id' => $walletA->id,
        ])->assertStatus(422)->assertJsonPath('code', 'bank_wallet_not_found');

        // Disconnecting (nothing) in B leaves A untouched.
        $this->deleteJson('/api/bank/connection')->assertOk();
        $this->assertSame(
            BankConnection::STATUS_CONNECTED,
            BankConnection::where('household_id', $householdA->id)->firstOrFail()->status,
        );

        // A state issued to A cannot be redeemed by B.
        Sanctum::actingAs($userA);
        $auth = $this->postJson('/api/bank/auth', ['aspsp_name' => 'Példa Bank'])
            ->assertOk()->json('data');
        Sanctum::actingAs($userB);
        $this->postJson('/api/bank/callback', [
            'code' => 'callback-code-1',
            'state' => $auth['state'],
        ])->assertStatus(422)->assertJsonPath('code', 'bank_invalid_state');
    }

    public function test_auth_rejects_unknown_bank_and_bad_state(): void
    {
        $user = $this->makeUser($this->makeHousehold());
        Sanctum::actingAs($user);

        $this->postJson('/api/bank/auth', ['aspsp_name' => 'Ismeretlen Bank'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'bank_aspsp_not_supported');

        $this->postJson('/api/bank/callback', [
            'code' => 'whatever',
            'state' => 'never-issued-state',
        ])->assertStatus(422)->assertJsonPath('code', 'bank_invalid_state');
    }

    public function test_balance_picking_prefers_huf_type_order_and_requires_huf(): void
    {
        $service = app(BankSyncService::class);

        $picked = $service->pickBalance([
            ['balance_amount' => ['amount' => '1.00', 'currency' => 'HUF'], 'balance_type' => 'ITBD', 'reference_date' => '2026-12-14'],
            ['balance_amount' => ['amount' => '2.00', 'currency' => 'HUF'], 'balance_type' => 'CLAV', 'reference_date' => '2026-12-13'],
            ['balance_amount' => ['amount' => '3.00', 'currency' => 'EUR'], 'balance_type' => 'ITAV', 'reference_date' => '2026-12-14'],
            ['balance_amount' => ['amount' => 'not-a-number', 'currency' => 'HUF'], 'balance_type' => 'ITAV'],
        ]);
        $this->assertSame(2.0, $picked['amount']);
        $this->assertSame('CLAV', $picked['type']);

        try {
            $service->pickBalance([
                ['balance_amount' => ['amount' => '3.00', 'currency' => 'EUR'], 'balance_type' => 'ITAV'],
            ]);
            $this->fail('Expected EnableBankingException');
        } catch (EnableBankingException $e) {
            $this->assertSame('bank_no_huf_balance', $e->errorCode);
        }
    }

    public function test_cron_syncs_daily_and_reminds_about_expiry_once(): void
    {
        $household = $this->makeHousehold();
        $user = $this->makeUser($household);
        $this->connect($user);

        $connection = BankConnection::firstOrFail();
        $connection->forceFill([
            'consent_valid_until' => CarbonImmutable::now('Europe/Budapest')
                ->addDays(3)->setTime(12, 0),
            'last_synced_at' => CarbonImmutable::now('UTC')->subDay(),
        ])->save();
        $this->sharedWallet($household)->forceFill([
            'bank_balance_synced_at' => CarbonImmutable::now('UTC')->subDay(),
        ])->save();

        $this->enablePush($user);
        $this->addSubscription($user);
        $fake = $this->fakePushSender();
        $this->bankAmount = '150000.00';

        $this->postJson('/api/cron/bank-sync')->assertUnauthorized();

        $this->postJson('/api/cron/bank-sync', [], ['X-Cron-Secret' => 'test-cron-secret'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('bank.synced', 1)
            ->assertJsonPath('bank.reminders_sent', 1)
            ->assertJsonPath('bank.push_sent', 1);

        $this->assertSame(150000.0, (float) $this->sharedWallet($household)->fresh()->manual_balance);
        $this->assertCount(1, $fake->sent);
        $payload = $fake->sent[0]['payload'];
        $this->assertStringContainsString('3 nap múlva lejár', $payload->body);
        $this->assertStringNotContainsString('150', $payload->body);
        $this->assertSame('bank_consent_expiry', $payload->data['type']);

        // Same day again: daily guard skips the sync, reminder deduped.
        $this->bankAmount = '160000.00';
        $this->postJson('/api/cron/bank-sync', [], ['X-Cron-Secret' => 'test-cron-secret'])
            ->assertOk()
            ->assertJsonPath('bank.synced', 0)
            ->assertJsonPath('bank.skipped', 1)
            ->assertJsonPath('bank.reminders_sent', 0);
        $this->assertCount(1, $fake->sent);
        $this->assertSame(150000.0, (float) $this->sharedWallet($household)->fresh()->manual_balance);
    }

    public function test_cron_reports_not_configured_without_secrets(): void
    {
        config([
            'enable_banking.app_id' => null,
            'enable_banking.private_key' => null,
        ]);

        $this->postJson('/api/cron/bank-sync', [], ['X-Cron-Secret' => 'test-cron-secret'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('bank.status', 'not_configured')
            ->assertJsonPath('bank.checked', 0);
    }
}
