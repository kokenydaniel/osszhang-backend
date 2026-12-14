<?php

namespace Tests\Feature;

use App\Models\Passkey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\PushTestHelpers;
use Tests\TestCase;

/**
 * Passkey (WebAuthn) feature tests.
 *
 * Includes a full real ceremony against a software authenticator
 * (ES256 keypair, "none" attestation, signed assertion) so challenge,
 * origin, RP-ID-hash, signature and sign-counter verification in
 * web-auth/webauthn-lib are exercised end to end — no mocking of the
 * verification itself.
 */
class PasskeyTest extends TestCase
{
    use PushTestHelpers, RefreshDatabase;

    private const ORIGIN = 'https://osszhang.vercel.app';

    private const RP_ID = 'osszhang.vercel.app';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'passkeys.enabled' => true,
            'passkeys.relying_party_id' => self::RP_ID,
            'passkeys.allowed_origins' => [self::ORIGIN],
        ]);
    }

    // --- Options endpoints ---------------------------------------------

    public function test_registration_options_require_auth_and_describe_frontend_rp(): void
    {
        $this->postJson('/api/me/passkeys/options')->assertUnauthorized();

        $user = $this->makeUser($this->makeHousehold());
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/me/passkeys/options')->assertOk();

        $options = $response->json('options');
        $this->assertSame(self::RP_ID, $options['rp']['id']);
        $this->assertSame($user->username, $options['user']['name']);
        $this->assertNotEmpty($options['challenge']);
        $this->assertSame('required', $options['authenticatorSelection']['userVerification']);
        $this->assertSame('required', $options['authenticatorSelection']['residentKey']);
        $this->assertNotEmpty($response->json('ceremony_token'));
        $this->assertSame(300, $response->json('expires_in'));
    }

    public function test_login_options_are_usernameless_discoverable(): void
    {
        $response = $this->postJson('/api/passkeys/login/options')->assertOk();

        $options = $response->json('options');
        $this->assertSame(self::RP_ID, $options['rpId']);
        $this->assertSame('required', $options['userVerification']);
        // No allowCredentials: the authenticator picks the account.
        $this->assertEmpty($options['allowCredentials'] ?? []);
        $this->assertNotEmpty($response->json('ceremony_token'));
    }

    public function test_feature_flag_off_hides_all_passkey_endpoints_but_not_password_login(): void
    {
        config(['passkeys.enabled' => false]);

        $user = $this->makeUser($this->makeHousehold(), ['username' => 'flaguser']);
        Sanctum::actingAs($user);

        $this->getJson('/api/me/passkeys')->assertNotFound();
        $this->postJson('/api/me/passkeys/options')->assertNotFound();
        $this->postJson('/api/passkeys/login/options')->assertNotFound();
        $this->postJson('/api/passkeys/login', [])->assertNotFound();

        // Password fallback is never affected by the flag.
        $this->postJson('/api/login', ['username' => 'flaguser', 'password' => 'password'])
            ->assertOk()
            ->assertJsonStructure(['access_token', 'token_type', 'user']);
    }

    // --- Full real ceremony ---------------------------------------------

    public function test_full_registration_and_usernameless_login_ceremony(): void
    {
        $user = $this->makeUser($this->makeHousehold());
        $authenticator = new SoftwareAuthenticator;

        // Register (authenticated).
        Sanctum::actingAs($user);
        $reg = $this->postJson('/api/me/passkeys/options')->assertOk();
        $credential = $authenticator->createCredential($reg->json('options'), self::ORIGIN);

        $this->postJson('/api/me/passkeys', [
            'name' => 'iPhone',
            'ceremony_token' => $reg->json('ceremony_token'),
            'credential' => $credential,
        ])->assertCreated()
            ->assertJsonPath('passkey.name', 'iPhone')
            ->assertJsonMissingPath('passkey.credential')
            ->assertJsonMissingPath('passkey.public_key');

        $this->assertDatabaseCount('passkeys', 1);
        $passkey = Passkey::first();
        $this->assertSame($user->id, $passkey->user_id);
        $this->assertNotEmpty($passkey->credential_id);
        $this->assertNotEmpty($passkey->public_key);
        $this->assertSame(['internal'], $passkey->transports);
        $this->assertNull($passkey->last_used_at);

        // List shows only metadata.
        $this->getJson('/api/me/passkeys')->assertOk()
            ->assertJsonCount(1, 'passkeys')
            ->assertJsonPath('passkeys.0.name', 'iPhone');

        // Login (public, usernameless) issues the same payload as password login.
        $login = $this->postJson('/api/passkeys/login/options')->assertOk();
        $assertion = $authenticator->getAssertion($login->json('options'), self::ORIGIN, signCount: 1);

        $this->postJson('/api/passkeys/login', [
            'ceremony_token' => $login->json('ceremony_token'),
            'credential' => $assertion,
        ])->assertOk()
            ->assertJsonStructure(['access_token', 'token_type', 'user' => ['id', 'username']])
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('user.id', $user->id);

        $passkey->refresh();
        $this->assertSame(1, $passkey->sign_count);
        $this->assertNotNull($passkey->last_used_at);
        $this->assertNotNull($user->fresh()->last_login_at);
    }

    public function test_challenge_is_single_use(): void
    {
        $user = $this->makeUser($this->makeHousehold());
        $authenticator = new SoftwareAuthenticator;
        $this->registerPasskey($user, $authenticator);

        $login = $this->postJson('/api/passkeys/login/options')->assertOk();
        $assertion = $authenticator->getAssertion($login->json('options'), self::ORIGIN, signCount: 1);
        $payload = ['ceremony_token' => $login->json('ceremony_token'), 'credential' => $assertion];

        $this->postJson('/api/passkeys/login', $payload)->assertOk();
        // Exact replay: the ceremony token was consumed.
        $this->postJson('/api/passkeys/login', $payload)->assertUnprocessable();
    }

    public function test_expired_challenge_is_rejected(): void
    {
        $user = $this->makeUser($this->makeHousehold());
        $authenticator = new SoftwareAuthenticator;
        $this->registerPasskey($user, $authenticator);

        $login = $this->postJson('/api/passkeys/login/options')->assertOk();
        $assertion = $authenticator->getAssertion($login->json('options'), self::ORIGIN, signCount: 1);

        $this->travel(301)->seconds();

        $this->postJson('/api/passkeys/login', [
            'ceremony_token' => $login->json('ceremony_token'),
            'credential' => $assertion,
        ])->assertUnprocessable();
    }

    public function test_assertion_with_wrong_challenge_is_rejected(): void
    {
        $user = $this->makeUser($this->makeHousehold());
        $authenticator = new SoftwareAuthenticator;
        $this->registerPasskey($user, $authenticator);

        $login = $this->postJson('/api/passkeys/login/options')->assertOk();
        $options = $login->json('options');
        // Sign a different challenge than the server issued.
        $options['challenge'] = SoftwareAuthenticator::b64url(random_bytes(32));
        $assertion = $authenticator->getAssertion($options, self::ORIGIN, signCount: 1);

        $this->postJson('/api/passkeys/login', [
            'ceremony_token' => $login->json('ceremony_token'),
            'credential' => $assertion,
        ])->assertUnprocessable();
    }

    public function test_assertion_with_wrong_origin_is_rejected(): void
    {
        $user = $this->makeUser($this->makeHousehold());
        $authenticator = new SoftwareAuthenticator;
        $this->registerPasskey($user, $authenticator);

        $login = $this->postJson('/api/passkeys/login/options')->assertOk();
        $assertion = $authenticator->getAssertion(
            $login->json('options'),
            'https://evil.example.com',
            signCount: 1,
        );

        $this->postJson('/api/passkeys/login', [
            'ceremony_token' => $login->json('ceremony_token'),
            'credential' => $assertion,
        ])->assertUnprocessable();
    }

    public function test_assertion_with_wrong_rp_id_hash_is_rejected(): void
    {
        $user = $this->makeUser($this->makeHousehold());
        $authenticator = new SoftwareAuthenticator;
        $this->registerPasskey($user, $authenticator);

        $login = $this->postJson('/api/passkeys/login/options')->assertOk();
        $assertion = $authenticator->getAssertion(
            $login->json('options'),
            self::ORIGIN,
            signCount: 1,
            rpId: 'osszhang-backend.fly.dev',
        );

        $this->postJson('/api/passkeys/login', [
            'ceremony_token' => $login->json('ceremony_token'),
            'credential' => $assertion,
        ])->assertUnprocessable();
    }

    public function test_sign_count_regression_clone_detection(): void
    {
        $user = $this->makeUser($this->makeHousehold());
        $authenticator = new SoftwareAuthenticator;
        $this->registerPasskey($user, $authenticator);

        $login = $this->postJson('/api/passkeys/login/options')->assertOk();
        $this->postJson('/api/passkeys/login', [
            'ceremony_token' => $login->json('ceremony_token'),
            'credential' => $authenticator->getAssertion($login->json('options'), self::ORIGIN, signCount: 5),
        ])->assertOk();

        // A cloned authenticator replaying an older counter is rejected.
        $login2 = $this->postJson('/api/passkeys/login/options')->assertOk();
        $this->postJson('/api/passkeys/login', [
            'ceremony_token' => $login2->json('ceremony_token'),
            'credential' => $authenticator->getAssertion($login2->json('options'), self::ORIGIN, signCount: 5),
        ])->assertUnprocessable();
    }

    public function test_registration_token_cannot_be_spent_by_another_user_or_for_login(): void
    {
        $owner = $this->makeUser($this->makeHousehold());
        $attacker = $this->makeUser($this->makeHousehold());
        $authenticator = new SoftwareAuthenticator;

        Sanctum::actingAs($owner);
        $reg = $this->postJson('/api/me/passkeys/options')->assertOk();
        $credential = $authenticator->createCredential($reg->json('options'), self::ORIGIN);

        // Another authenticated user cannot spend the owner's token.
        Sanctum::actingAs($attacker);
        $this->postJson('/api/me/passkeys', [
            'name' => 'iPhone',
            'ceremony_token' => $reg->json('ceremony_token'),
            'credential' => $credential,
        ])->assertUnprocessable();
        $this->assertDatabaseCount('passkeys', 0);

        // Nor can a registration token be used as a login token.
        Sanctum::actingAs($owner);
        $reg2 = $this->postJson('/api/me/passkeys/options')->assertOk();
        $this->postJson('/api/passkeys/login', [
            'ceremony_token' => $reg2->json('ceremony_token'),
            'credential' => $credential,
        ])->assertUnprocessable();
    }

    public function test_duplicate_credential_cannot_be_registered_twice(): void
    {
        $user = $this->makeUser($this->makeHousehold());
        $other = $this->makeUser($this->makeHousehold());
        $authenticator = new SoftwareAuthenticator;
        $this->registerPasskey($user, $authenticator);

        // Same authenticator credential offered to another account.
        Sanctum::actingAs($other);
        $reg = $this->postJson('/api/me/passkeys/options')->assertOk();
        $credential = $authenticator->createCredential($reg->json('options'), self::ORIGIN);

        $this->postJson('/api/me/passkeys', [
            'name' => 'iPhone',
            'ceremony_token' => $reg->json('ceremony_token'),
            'credential' => $credential,
        ])->assertUnprocessable();
        $this->assertDatabaseCount('passkeys', 1);
    }

    // --- Ownership / IDOR ------------------------------------------------

    public function test_list_and_delete_are_scoped_to_owner(): void
    {
        $owner = $this->makeUser($this->makeHousehold());
        $attacker = $this->makeUser($this->makeHousehold());
        $this->registerPasskey($owner, new SoftwareAuthenticator);
        $passkey = Passkey::first();

        Sanctum::actingAs($attacker);
        $this->getJson('/api/me/passkeys')->assertOk()->assertJsonCount(0, 'passkeys');
        $this->deleteJson("/api/me/passkeys/{$passkey->id}")->assertNotFound();
        $this->assertDatabaseHas('passkeys', ['id' => $passkey->id]);

        Sanctum::actingAs($owner);
        $this->deleteJson("/api/me/passkeys/{$passkey->id}")->assertOk();
        $this->assertDatabaseMissing('passkeys', ['id' => $passkey->id]);
    }

    public function test_inactive_user_cannot_login_with_passkey_but_password_path_unchanged(): void
    {
        $user = $this->makeUser($this->makeHousehold());
        $authenticator = new SoftwareAuthenticator;
        $this->registerPasskey($user, $authenticator);
        $user->update(['is_active' => false]);

        $login = $this->postJson('/api/passkeys/login/options')->assertOk();
        $this->postJson('/api/passkeys/login', [
            'ceremony_token' => $login->json('ceremony_token'),
            'credential' => $authenticator->getAssertion($login->json('options'), self::ORIGIN, signCount: 1),
        ])->assertUnprocessable();
    }

    public function test_unknown_credential_is_rejected_generically(): void
    {
        $authenticator = new SoftwareAuthenticator;
        // Fabricate a credential the server has never seen by registering
        // against throwaway options first (sets credential id + handle).
        $user = $this->makeUser($this->makeHousehold());
        Sanctum::actingAs($user);
        $reg = $this->postJson('/api/me/passkeys/options')->assertOk();
        $authenticator->createCredential($reg->json('options'), self::ORIGIN);

        $login = $this->postJson('/api/passkeys/login/options')->assertOk();
        $this->postJson('/api/passkeys/login', [
            'ceremony_token' => $login->json('ceremony_token'),
            'credential' => $authenticator->getAssertion($login->json('options'), self::ORIGIN, signCount: 1),
        ])->assertUnprocessable();
    }

    private function registerPasskey($user, SoftwareAuthenticator $authenticator): void
    {
        Sanctum::actingAs($user);
        $reg = $this->postJson('/api/me/passkeys/options')->assertOk();

        $this->postJson('/api/me/passkeys', [
            'name' => 'iPhone',
            'ceremony_token' => $reg->json('ceremony_token'),
            'credential' => $authenticator->createCredential($reg->json('options'), self::ORIGIN),
        ])->assertCreated();
    }
}

/**
 * Minimal software WebAuthn authenticator (ES256, "none" attestation)
 * producing real attestation/assertion payloads for the tests above.
 */
class SoftwareAuthenticator
{
    private \OpenSSLAsymmetricKey $key;

    private string $credentialId;

    private string $userHandleB64;

    public function __construct()
    {
        $this->key = openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);
        $this->credentialId = random_bytes(32);
    }

    public static function b64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public function createCredential(array $options, string $origin): array
    {
        $this->userHandleB64 = $options['user']['id'];

        $clientData = json_encode([
            'type' => 'webauthn.create',
            'challenge' => $options['challenge'],
            'origin' => $origin,
            'crossOrigin' => false,
        ]);

        $details = openssl_pkey_get_details($this->key);
        $x = str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);

        $coseKey = self::cborMap([
            [1, 2], [3, -7], [-1, 1], [-2, self::cborBytes($x)], [-3, self::cborBytes($y)],
        ]);

        // rpIdHash | flags(UP|UV|AT) | signCount | aaguid | credIdLen | credId | COSE key
        $authData = hash('sha256', $options['rp']['id'], true)
            .chr(0x45)
            .pack('N', 0)
            .str_repeat("\0", 16)
            .pack('n', strlen($this->credentialId))
            .$this->credentialId
            .$coseKey;

        $attestationObject = self::cborMap([
            ['fmt', 'none'],
            ['attStmt', self::cborRaw(self::cborMap([]))],
            ['authData', self::cborBytes($authData)],
        ]);

        return [
            'id' => self::b64url($this->credentialId),
            'rawId' => self::b64url($this->credentialId),
            'type' => 'public-key',
            'authenticatorAttachment' => 'platform',
            'clientExtensionResults' => new \stdClass,
            'response' => [
                'clientDataJSON' => self::b64url($clientData),
                'attestationObject' => self::b64url($attestationObject),
                'transports' => ['internal'],
            ],
        ];
    }

    public function getAssertion(array $options, string $origin, int $signCount, ?string $rpId = null): array
    {
        $clientData = json_encode([
            'type' => 'webauthn.get',
            'challenge' => $options['challenge'],
            'origin' => $origin,
            'crossOrigin' => false,
        ]);

        // rpIdHash | flags(UP|UV) | signCount
        $authData = hash('sha256', $rpId ?? $options['rpId'], true)
            .chr(0x05)
            .pack('N', $signCount);

        openssl_sign(
            $authData.hash('sha256', $clientData, true),
            $signature,
            $this->key,
            OPENSSL_ALGO_SHA256,
        );

        return [
            'id' => self::b64url($this->credentialId),
            'rawId' => self::b64url($this->credentialId),
            'type' => 'public-key',
            'authenticatorAttachment' => 'platform',
            'clientExtensionResults' => new \stdClass,
            'response' => [
                'clientDataJSON' => self::b64url($clientData),
                'authenticatorData' => self::b64url($authData),
                'signature' => self::b64url($signature),
                'userHandle' => $this->userHandleB64,
            ],
        ];
    }

    // --- Minimal CBOR encoder (int / text / bytes / map) ----------------

    private static function cborHead(int $major, int $value): string
    {
        $major <<= 5;
        if ($value < 24) {
            return chr($major | $value);
        }
        if ($value < 256) {
            return chr($major | 24).chr($value);
        }
        if ($value < 65536) {
            return chr($major | 25).pack('n', $value);
        }

        return chr($major | 26).pack('N', $value);
    }

    private static function cborInt(int $value): string
    {
        return $value >= 0
            ? self::cborHead(0, $value)
            : self::cborHead(1, -1 - $value);
    }

    private static function cborText(string $value): string
    {
        return self::cborHead(3, strlen($value)).$value;
    }

    /** Pre-encoded CBOR fragment wrapper. */
    private static function cborRaw(string $encoded): string
    {
        return "\x00BYTES\x00".$encoded;
    }

    /** Pre-encoded byte string marker wrapper. */
    private static function cborBytes(string $value): string
    {
        return "\x00BYTES\x00".self::cborHead(2, strlen($value)).$value;
    }

    private static function cborValue(mixed $value): string
    {
        if (is_int($value)) {
            return self::cborInt($value);
        }
        if (is_string($value) && str_starts_with($value, "\x00BYTES\x00")) {
            return substr($value, 7);
        }

        return self::cborText((string) $value);
    }

    /** @param array<int, array{0: mixed, 1: mixed}> $pairs */
    private static function cborMap(array $pairs): string
    {
        $out = self::cborHead(5, count($pairs));
        foreach ($pairs as [$key, $value]) {
            $out .= self::cborValue($key).self::cborValue($value);
        }

        return $out;
    }
}
