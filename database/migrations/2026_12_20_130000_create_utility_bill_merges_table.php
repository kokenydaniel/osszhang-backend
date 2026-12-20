<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive only: reversible duplicate utility-bill merges.
 *
 * One row per user-confirmed merge of two utility bills. The full
 * pre-merge state of both bills (plus the post-merge state of the
 * kept bill, used to refuse an undo that would overwrite later
 * edits) lives in encrypted_snapshot, encrypted with the household
 * cipher, so no amounts or payer details are stored in plain text.
 * keep/duplicate ids are plain indexed ids without a foreign key:
 * the duplicate row is deleted by the merge itself, and the kept
 * row may be deleted later without losing the merge record.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('utility_bill_merges')) {
            return;
        }

        Schema::create('utility_bill_merges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('keep_utility_id')->index();
            $table->unsignedBigInteger('duplicate_utility_id')->index();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->longText('encrypted_snapshot');
            $table->timestamp('undone_at')->nullable();
            $table->timestamps();
            $table->index(['household_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('utility_bill_merges');
    }
};
