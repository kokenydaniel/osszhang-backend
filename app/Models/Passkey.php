<?php

namespace App\Models;

use Laravel\Passkeys\Passkey as BasePasskey;

/**
 * A registered passkey credential. Extends the laravel/passkeys model
 * with denormalized public_key / sign_count / transports columns.
 *
 * The raw credential record and public key are never serialized to the
 * API; clients only see id, name, authenticator label and timestamps.
 */
class Passkey extends BasePasskey
{
    protected $fillable = [
        'name',
        'credential_id',
        'credential',
        'public_key',
        'sign_count',
        'transports',
    ];

    protected $hidden = [
        'credential',
        'credential_id',
        'public_key',
    ];

    protected function casts(): array
    {
        return [
            'credential' => 'json',
            'transports' => 'array',
            'sign_count' => 'integer',
            'last_used_at' => 'datetime',
        ];
    }

    /**
     * Keep the denormalized columns in sync with the serialized
     * CredentialRecord (called after registration and after each
     * successful authentication, when the counter may have moved).
     */
    public function syncDenormalizedColumns(): void
    {
        $credential = is_array($this->credential) ? $this->credential : [];

        $publicKey = $credential['credentialPublicKey'] ?? null;
        $counter = $credential['counter'] ?? null;
        $transports = $credential['transports'] ?? null;

        $this->forceFill([
            'public_key' => is_string($publicKey) ? $publicKey : $this->public_key,
            'sign_count' => is_numeric($counter) ? (int) $counter : $this->sign_count,
            'transports' => is_array($transports) ? array_values($transports) : $this->transports,
        ])->save();
    }
}
