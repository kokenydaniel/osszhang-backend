<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use ParagonIE\ConstantTime\Base64UrlSafe;

/**
 * Stateless WebAuthn challenge storage for the token API.
 *
 * The package's own controllers keep the ceremony options in the PHP
 * session, which does not exist here (Sanctum bearer tokens, frontend on
 * another origin). Instead the options (which embed the random 32-byte
 * challenge) are stored server-side in the cache under a random opaque
 * ceremony token that is handed to the client; the client returns the
 * token with the credential. The token itself is never stored — only
 * its SHA-256 hash is used as the cache key.
 *
 * Guarantees:
 *  - 5-minute TTL (config passkeys.challenge_ttl),
 *  - single-use: consuming pulls (and deletes) the entry under a cache
 *    lock, so a replayed ceremony token finds nothing,
 *  - bound to the ceremony type, and for registration also to the user
 *    who requested the options — a registration token cannot be spent
 *    by another account, and a login token cannot register a credential.
 *
 * The cache store is the database in production (CACHE_STORE=database),
 * so this works across Fly.io machines without sticky sessions.
 */
class PasskeyChallengeStore
{
    public const TYPE_REGISTRATION = 'registration';

    public const TYPE_AUTHENTICATION = 'authentication';

    /**
     * Store serialized ceremony options and return the opaque token the
     * client must present when completing the ceremony.
     */
    public function put(string $type, ?int $userId, string $serializedOptions): string
    {
        $token = Base64UrlSafe::encodeUnpadded(random_bytes(32));

        Cache::put($this->key($token), [
            'type' => $type,
            'user_id' => $userId,
            'options' => $serializedOptions,
        ], now()->addSeconds($this->ttl()));

        return $token;
    }

    /**
     * Consume a ceremony token exactly once. Returns the serialized
     * options, or null when the token is unknown, expired, already used,
     * or bound to a different ceremony type / user.
     */
    public function pull(string $token, string $type, ?int $userId = null): ?string
    {
        if ($token === '' || strlen($token) > 128) {
            return null;
        }

        $key = $this->key($token);

        // Pull under a lock so two concurrent requests presenting the
        // same token cannot both read the challenge (replay race).
        $lock = Cache::lock($key.':lock', 5);

        try {
            $lock->block(2);
        } catch (\Throwable) {
            return null;
        }

        try {
            $entry = Cache::pull($key);
        } finally {
            $lock->release();
        }

        if (! is_array($entry)
            || ($entry['type'] ?? null) !== $type
            || ! is_string($entry['options'] ?? null)) {
            return null;
        }

        // Registration ceremonies are bound to the requesting user.
        if ($type === self::TYPE_REGISTRATION
            && (int) ($entry['user_id'] ?? 0) !== (int) $userId) {
            return null;
        }

        return $entry['options'];
    }

    public function ttl(): int
    {
        return max(30, (int) config('passkeys.challenge_ttl', 300));
    }

    private function key(string $token): string
    {
        return 'passkey-ceremony:'.hash('sha256', $token);
    }
}
