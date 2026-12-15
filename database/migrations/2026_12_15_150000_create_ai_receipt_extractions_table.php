<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive only: pending AI receipt extractions.
 *
 * attachments.attachable_type/id are NOT NULL, so a receipt image that
 * was extracted but not yet linked to a budget item cannot live in the
 * attachments table. This table holds the private stored file (same
 * encrypted household storage as attachments) until the user confirms
 * the item; attaching then creates a regular Attachment row pointing at
 * the very same stored file, so the image stays with the item and shows
 * up in the existing attachment list/download endpoints.
 *
 * Every row also counts as one monthly extraction attempt (successful
 * or failed at the model), which is what the per-household monthly
 * limit is enforced against. Extracted merchant/amount/date values are
 * deliberately NOT persisted here; they are returned to the caller only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ai_receipt_extractions')) {
            Schema::create('ai_receipt_extractions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('household_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('attachment_id')->nullable()->constrained('attachments')->nullOnDelete();
                // pending | succeeded | failed | attached
                $table->string('status', 32)->default('pending');
                $table->string('model')->nullable();
                $table->string('disk', 32)->nullable();
                $table->string('path')->nullable();
                $table->string('original_name')->nullable();
                $table->string('mime', 127)->nullable();
                $table->unsignedBigInteger('size_bytes')->default(0);
                $table->string('scan_status', 32)->default('pending_scan');
                $table->timestamp('scan_checked_at')->nullable();
                $table->timestamps();
                $table->index(['household_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_receipt_extractions');
    }
};
