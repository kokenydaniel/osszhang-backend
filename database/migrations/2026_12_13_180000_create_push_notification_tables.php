<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('push_subscriptions')) {
            Schema::create('push_subscriptions', function (Blueprint $table) {
                $table->id();
                // Package-compatible polymorphic owner (the User model).
                $table->morphs('subscribable');
                $table->string('endpoint', 1024)->unique();
                $table->string('public_key')->nullable();
                $table->string('auth_token')->nullable();
                $table->string('content_encoding')->nullable();
                $table->string('user_agent', 512)->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('user_push_preferences')) {
            Schema::create('user_push_preferences', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
                // Default off: nothing is sent until the user opts in.
                $table->boolean('enabled')->default(false);
                $table->boolean('utilities')->default(true);
                $table->boolean('meters')->default(true);
                $table->boolean('debts')->default(true);
                $table->boolean('insurance')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('push_notification_deliveries')) {
            Schema::create('push_notification_deliveries', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->date('local_date');
                $table->string('summary_type', 64)->default('daily_summary');
                $table->string('status', 32)->default('sending');
                // Category counts only — never amounts or names.
                $table->json('categories')->nullable();
                $table->unsignedInteger('subscription_count')->default(0);
                $table->unsignedInteger('sent_count')->default(0);
                $table->unsignedInteger('failed_count')->default(0);
                $table->timestamp('sent_at')->nullable();
                $table->timestamps();

                $table->unique(['user_id', 'local_date', 'summary_type'], 'push_deliveries_user_date_type_unique');
                $table->index('local_date');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('push_notification_deliveries');
        Schema::dropIfExists('user_push_preferences');
        Schema::dropIfExists('push_subscriptions');
    }
};
