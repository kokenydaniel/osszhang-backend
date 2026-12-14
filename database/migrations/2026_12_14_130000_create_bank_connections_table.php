<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive only: Bank balance sync via Enable Banking.
 *
 * One connection per household+provider. session_id / account_uid are
 * stored encrypted (model casts) and never exposed by the API.
 *
 * Balance design (single source of truth per concern):
 *  - bank_connections.last_balance_amount = last balance read from the bank
 *  - bank_connections.manual_override     = user pinned a manual balance;
 *                                           syncs keep refreshing
 *                                           last_balance_amount but must not
 *                                           touch the effective balance
 *  - wallets.manual_balance               = the EFFECTIVE balance every
 *                                           existing calculation already
 *                                           reads; a sync copies the bank
 *                                           balance into it unless override
 *                                           is on, a manual edit sets it and
 *                                           turns override on
 *  - wallets.bank_balance / bank_balance_synced_at / balance_source /
 *    manual_override are a denormalised mirror for display, updated in
 *    the same transaction as the connection row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->foreignId('wallet_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider', 32)->default('enable_banking');
            $table->string('aspsp_name')->nullable();
            $table->string('aspsp_country', 2)->nullable();
            // Encrypted at rest via model casts; text because ciphertext
            // is far longer than the plain identifier.
            $table->text('session_id')->nullable();
            $table->text('account_uid')->nullable();
            $table->string('account_currency', 3)->nullable();
            $table->timestamp('consent_valid_until')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->decimal('last_balance_amount', 15, 2)->nullable();
            $table->string('balance_type', 16)->nullable();
            $table->date('balance_reference_date')->nullable();
            $table->boolean('manual_override')->default(false);
            // not_connected | connected | expired | error | disconnected
            $table->string('status', 32)->default('not_connected');
            $table->string('last_error_code', 64)->nullable();
            // Consent-expiry push dedupe: which expiry date we already
            // reminded about, and at which threshold (14/3/0 days left).
            $table->date('expiry_reminded_for')->nullable();
            $table->unsignedSmallInteger('expiry_reminder_threshold')->nullable();
            $table->timestamps();

            $table->unique(['household_id', 'provider']);
            $table->index(['status', 'consent_valid_until']);
        });

        Schema::table('wallets', function (Blueprint $table) {
            $table->decimal('bank_balance', 15, 2)->nullable()->after('manual_balance');
            $table->timestamp('bank_balance_synced_at')->nullable()->after('bank_balance');
            // manual | bank — where the effective manual_balance came from.
            $table->string('balance_source', 16)->default('manual')->after('bank_balance_synced_at');
            $table->boolean('manual_override')->default(false)->after('balance_source');
        });
    }

    public function down(): void
    {
        Schema::table('wallets', function (Blueprint $table) {
            $table->dropColumn([
                'bank_balance',
                'bank_balance_synced_at',
                'balance_source',
                'manual_override',
            ]);
        });

        Schema::dropIfExists('bank_connections');
    }
};
