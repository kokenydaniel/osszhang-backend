<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Passkey;
use App\Models\User;
use App\Services\AuthService;
use App\Services\PasskeyChallengeStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Actions\DeletePasskey;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Support\WebAuthn;
use Throwable;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * Passkey (WebAuthn / Face ID) endpoints for the Sanctum token API.
 *
 * We use the first-party laravel/passkeys actions (which delegate all
 * cryptography to web-auth/webauthn-lib: challenge, origin, RP ID hash,
 * signature and sign-counter/clone checks) but NOT the package's
 * controllers/routes: those assume session cookies + a stateful guard
 * on the same origin. Here the frontend is on osszhang.vercel.app and
 * the API on fly.dev, so ceremonies are bound by a single-use,
 * cache-stored challenge token instead of the session
 * (see PasskeyChallengeStore), and a successful assertion issues the
 * exact same Sanctum token payload as password login.
 *
 * Password login is untouched and always remains as fallback.
 */
class PasskeyController extends Controller
{
    public function __construct(
        private readonly PasskeyChallengeStore $challenges,
        private readonly AuthService $authService,
    ) {}

    // --- Authenticated management -------------------------------------

    /** List the caller's own passkeys (never anyone else's). */
    public function index(Request $request): JsonResponse
    {
        $this->ensureEnabled();

        $passkeys = $request->user()->passkeys()
            ->orderBy('created_at')
            ->get()
            ->map(fn (Passkey $passkey) => $this->present($passkey))
            ->all();

        return response()->json(['passkeys' => $passkeys]);
    }

    /** Registration options for the authenticated user. */
    public function registrationOptions(Request $request, GenerateRegistrationOptions $generate): JsonResponse
    {
        $this->ensureEnabled();

        $user = $request->user();
        $options = $generate($user);

        $token = $this->challenges->put(
            PasskeyChallengeStore::TYPE_REGISTRATION,
            $user->id,
            WebAuthn::toJson($options),
        );

        return response()->json([
            'options' => WebAuthn::toBrowserArray($options),
            'ceremony_token' => $token,
            'expires_in' => $this->challenges->ttl(),
        ]);
    }

    /** Verify an attestation and store the new passkey for the caller. */
    public function store(Request $request, StorePasskey $storePasskey): JsonResponse
    {
        $this->ensureEnabled();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:64'],
            'ceremony_token' => ['required', 'string', 'max:128'],
            'credential' => ['required', 'array'],
            'credential.id' => ['required', 'string'],
            'credential.rawId' => ['required', 'string'],
            'credential.type' => ['required', 'string', 'in:public-key'],
            'credential.response' => ['required', 'array'],
        ]);

        $user = $request->user();

        $serialized = $this->challenges->pull(
            $validated['ceremony_token'],
            PasskeyChallengeStore::TYPE_REGISTRATION,
            $user->id,
        );

        if ($serialized === null) {
            throw $this->expired();
        }

        try {
            $options = WebAuthn::fromJson($serialized, PublicKeyCredentialCreationOptions::class);
            $credential = $this->decodeCredential($validated['credential']);

            /** @var Passkey $passkey */
            $passkey = $storePasskey($user, trim($validated['name']), $credential, $options);
        } catch (InvalidPasskeyException) {
            // Do not leak which check failed (challenge / origin / RP /
            // duplicate credential) to the client.
            throw ValidationException::withMessages([
                'credential' => ['A passkey regisztrációja nem sikerült. Próbáld újra.'],
            ]);
        }

        $passkey->syncDenormalizedColumns();

        return response()->json(['passkey' => $this->present($passkey->fresh())], 201);
    }

    /** Delete one of the caller's own passkeys. Others' ids 404. */
    public function destroy(Request $request, int $passkeyId, DeletePasskey $deletePasskey): JsonResponse
    {
        $this->ensureEnabled();

        $record = $request->user()->passkeys()->whereKey($passkeyId)->first();

        if (! $record instanceof Passkey) {
            abort(404);
        }

        $deletePasskey($request->user(), $record);

        return response()->json(['message' => 'Passkey törölve.']);
    }

    // --- Public (usernameless) login -----------------------------------

    /**
     * Authentication options with no allowCredentials: discoverable
     * credentials let the authenticator (Face ID / iCloud Keychain)
     * pick the account, so no username is needed.
     */
    public function loginOptions(GenerateVerificationOptions $generate): JsonResponse
    {
        $this->ensureEnabled();

        $options = $generate();

        $token = $this->challenges->put(
            PasskeyChallengeStore::TYPE_AUTHENTICATION,
            null,
            WebAuthn::toJson($options),
        );

        return response()->json([
            'options' => WebAuthn::toBrowserArray($options),
            'ceremony_token' => $token,
            'expires_in' => $this->challenges->ttl(),
        ]);
    }

    /** Verify an assertion and issue a Sanctum token (same shape as login). */
    public function login(Request $request, VerifyPasskey $verify): JsonResponse
    {
        $this->ensureEnabled();

        $validated = $request->validate([
            'ceremony_token' => ['required', 'string', 'max:128'],
            'credential' => ['required', 'array'],
            'credential.id' => ['required', 'string'],
            'credential.rawId' => ['required', 'string'],
            'credential.type' => ['required', 'string', 'in:public-key'],
            'credential.response' => ['required', 'array'],
        ]);

        $serialized = $this->challenges->pull(
            $validated['ceremony_token'],
            PasskeyChallengeStore::TYPE_AUTHENTICATION,
        );

        if ($serialized === null) {
            throw $this->expired();
        }

        try {
            $options = WebAuthn::fromJson($serialized, PublicKeyCredentialRequestOptions::class);
            $credential = $this->decodeCredential($validated['credential']);

            /** @var Passkey $passkey */
            $passkey = $verify($credential, $options);
        } catch (InvalidPasskeyException) {
            throw ValidationException::withMessages([
                'credential' => ['A Face ID-s bejelentkezés nem sikerült. Próbáld újra, vagy lépj be jelszóval.'],
            ]);
        }

        // The action already persisted the updated credential (sign
        // counter) and last_used_at; mirror the denormalized columns.
        $passkey->syncDenormalizedColumns();

        $user = $passkey->user;

        if (! $user instanceof User || ! $user->is_active) {
            throw ValidationException::withMessages([
                'credential' => ['A fiók inaktív.'],
            ]);
        }

        return response()->json($this->authService->loginWithPasskey($user));
    }

    // --- Helpers --------------------------------------------------------

    private function ensureEnabled(): void
    {
        if (! config('passkeys.enabled', true)) {
            abort(404);
        }
    }

    private function expired(): ValidationException
    {
        return ValidationException::withMessages([
            'credential' => ['A művelet lejárt. Próbáld újra.'],
        ]);
    }

    private function decodeCredential(array $credential): PublicKeyCredential
    {
        try {
            return WebAuthn::fromJson(
                json_encode($credential, JSON_THROW_ON_ERROR),
                PublicKeyCredential::class,
            );
        } catch (Throwable $e) {
            // Log the precise reason server-side; the client only ever
            // sees the generic message below.
            report($e);

            throw ValidationException::withMessages([
                'credential' => ['Érvénytelen passkey-adat.'],
            ]);
        }
    }

    private function present(Passkey $passkey): array
    {
        return [
            'id' => $passkey->id,
            'name' => $passkey->name,
            'authenticator' => $passkey->authenticator,
            'transports' => $passkey->transports ?? [],
            'last_used_at' => $passkey->last_used_at?->toIso8601String(),
            'created_at' => $passkey->created_at?->toIso8601String(),
        ];
    }
}
