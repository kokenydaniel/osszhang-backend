<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('households', 'sharing_settings')) {
            Schema::table('households', function (Blueprint $table) {
                $table->json('sharing_settings')->nullable();
            });
        }

        if (! Schema::hasColumn('transactions', 'payer_user_id')) {
            Schema::table('transactions', function (Blueprint $table) {
                $table->foreignId('payer_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('sharing_rule')->nullable();
                $table->json('bearer_shares')->nullable();
            });
        }

        if (! Schema::hasTable('household_settlements')) {
            Schema::create('household_settlements', function (Blueprint $table) {
                $table->id();
                $table->foreignId('household_id')->constrained()->cascadeOnDelete();
                $table->foreignId('from_user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('to_user_id')->constrained('users')->cascadeOnDelete();
                $table->decimal('amount', 14, 2);
                $table->string('note')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->index(['household_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('household_settlements');

        if (Schema::hasColumn('transactions', 'payer_user_id')) {
            Schema::table('transactions', function (Blueprint $table) {
                $table->dropConstrainedForeignId('payer_user_id');
                $table->dropColumn(['sharing_rule', 'bearer_shares']);
            });
        }

        if (Schema::hasColumn('households', 'sharing_settings')) {
            Schema::table('households', function (Blueprint $table) {
                $table->dropColumn('sharing_settings');
            });
        }
    }
};
