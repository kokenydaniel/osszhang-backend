<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive document-linking state: a content hash for duplicate-safe
 * re-uploads, the household-encrypted extraction cache (so the same
 * file never consumes AI allowance twice) and the household-encrypted
 * pre-link bill snapshot that makes linking reversible.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('utility_document_extractions')) {
            return;
        }

        Schema::table('utility_document_extractions', function (Blueprint $table) {
            if (! Schema::hasColumn('utility_document_extractions', 'content_hash')) {
                $table->string('content_hash', 64)->nullable();
            }
            if (! Schema::hasColumn('utility_document_extractions', 'encrypted_payload')) {
                $table->longText('encrypted_payload')->nullable();
            }
            if (! Schema::hasColumn('utility_document_extractions', 'previous_bill_encrypted_payload')) {
                $table->longText('previous_bill_encrypted_payload')->nullable();
            }
        });

        $indexes = collect(Schema::getIndexes('utility_document_extractions'))
            ->pluck('name')->all();
        if (! in_array('utility_doc_household_hash_idx', $indexes, true)) {
            Schema::table('utility_document_extractions', function (Blueprint $table) {
                $table->index(
                    ['household_id', 'content_hash', 'status'],
                    'utility_doc_household_hash_idx',
                );
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('utility_document_extractions')) {
            return;
        }

        $indexes = collect(Schema::getIndexes('utility_document_extractions'))
            ->pluck('name')->all();
        if (in_array('utility_doc_household_hash_idx', $indexes, true)) {
            Schema::table('utility_document_extractions', function (Blueprint $table) {
                $table->dropIndex('utility_doc_household_hash_idx');
            });
        }

        $columns = array_values(array_filter(
            ['content_hash', 'encrypted_payload', 'previous_bill_encrypted_payload'],
            fn (string $column) => Schema::hasColumn('utility_document_extractions', $column),
        ));
        if ($columns !== []) {
            Schema::table('utility_document_extractions', function (Blueprint $table) use ($columns) {
                $table->dropColumn($columns);
            });
        }
    }
};
