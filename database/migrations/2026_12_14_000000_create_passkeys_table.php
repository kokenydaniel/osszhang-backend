<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Passkey (WebAuthn) credentials.
     *
     * `credential` holds the full serialized CredentialRecord from
     * web-auth/webauthn-lib (via laravel/passkeys): public key, counter,
     * transports, AAGUID, user handle, backup flags. It is the source of
     * truth for verification. `public_key`, `sign_count` and `transports`
     * are denormalized copies kept in sync on registration and on every
     * successful authentication, so clone detection (sign count) and
     * credential metadata are inspectable without deserializing.
     *
     * Password login is untouched: a user with zero rows here simply
     * keeps logging in with a password.
     */
    public function up(): void
    {
        Schema::create('passkeys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            // Base64url-encoded credential ID, globally unique: the same
            // authenticator credential can never be registered twice,
            // not even to a different account.
            $table->string('credential_id')->unique();
            $table->json('credential');
            // COSE public key (base64url), denormalized from `credential`.
            $table->text('public_key')->nullable();
            // Authenticator signature counter, denormalized; webauthn-lib
            // rejects assertions whose counter does not increase
            // (cloned-authenticator detection). Synced passkeys
            // (iCloud Keychain) legitimately report 0 forever.
            $table->unsignedBigInteger('sign_count')->default(0);
            $table->json('transports')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('passkeys');
    }
};
