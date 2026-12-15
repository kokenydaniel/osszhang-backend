<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive only: public registration becomes a waitlist (no user or
 * household is created until a platform admin approves), and uploaded
 * files gain a virus-scan status. Existing rows keep working: files
 * uploaded before this migration are honestly marked
 * "legacy_unscanned" instead of pretending they were checked.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('waitlist_entries')) {
            Schema::create('waitlist_entries', function (Blueprint $table) {
                $table->id();
                $table->string('first_name');
                $table->string('last_name')->default('');
                $table->string('username')->nullable();
                $table->string('email');
                // Bcrypt hash only; cleared on approve/reject. Nullable so
                // a decided entry never keeps a usable credential around.
                $table->string('password_hash')->nullable();
                $table->string('household_name');
                $table->string('status', 32)->default('pending');
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->foreignId('created_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('created_household_id')->nullable()->constrained('households')->nullOnDelete();
                $table->timestamps();
                $table->index(['email', 'status']);
                $table->index(['status', 'created_at']);
            });
        }

        foreach (['attachments', 'business_documents', 'user_feedback_report_attachments'] as $tableName) {
            if (Schema::hasTable($tableName) && ! Schema::hasColumn($tableName, 'scan_status')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->string('scan_status', 32)->default('legacy_unscanned');
                    $table->timestamp('scan_checked_at')->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['attachments', 'business_documents', 'user_feedback_report_attachments'] as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'scan_status')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropColumn(['scan_status', 'scan_checked_at']);
                });
            }
        }

        Schema::dropIfExists('waitlist_entries');
    }
};
