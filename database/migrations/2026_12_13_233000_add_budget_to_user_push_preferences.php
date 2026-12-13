<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_push_preferences')
            && ! Schema::hasColumn('user_push_preferences', 'budget')) {
            Schema::table('user_push_preferences', function (Blueprint $table) {
                $table->boolean('budget')->default(true);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('user_push_preferences')
            && Schema::hasColumn('user_push_preferences', 'budget')) {
            Schema::table('user_push_preferences', function (Blueprint $table) {
                $table->dropColumn('budget');
            });
        }
    }
};
