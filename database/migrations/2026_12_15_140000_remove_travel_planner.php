<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Removes the travel planner module completely, including its data.
 *
 * Irreversible data loss: every travel_plans row is deleted. Savings
 * accounts/goals themselves are preserved; only their travel_plan_id
 * link column is dropped. The down() method restores the empty schema
 * only, it cannot bring back the deleted plans or module settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Drop the savings link first so travel_plans can be dropped.
        // Savings rows (accounts and goals) are kept untouched.
        if (Schema::hasTable('savings') && Schema::hasColumn('savings', 'travel_plan_id')) {
            // Drops the foreign key and the column together (on SQLite
            // Laravel rebuilds the table, preserving all savings rows).
            Schema::table('savings', function (Blueprint $table) {
                $table->dropConstrainedForeignId('travel_plan_id');
            });
        }

        Schema::dropIfExists('travel_plans');

        if (Schema::hasTable('households') && Schema::hasColumn('households', 'travel_planner_enabled')) {
            Schema::table('households', function (Blueprint $table) {
                $table->dropColumn('travel_planner_enabled');
            });
        }

        // Stored module settings: user/invitation permission lists (JSON).
        foreach (['users', 'household_invitations'] as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'permissions')) {
                continue;
            }

            DB::table($table)
                ->whereNotNull('permissions')
                ->orderBy('id')
                ->each(function ($row) use ($table) {
                    $permissions = json_decode($row->permissions, true);
                    if (! is_array($permissions) || ! in_array('travel_planner', $permissions, true)) {
                        return;
                    }

                    DB::table($table)->where('id', $row->id)->update([
                        'permissions' => json_encode(array_values(array_diff($permissions, ['travel_planner']))),
                    ]);
                });
        }

        // Platform feature flags for the removed module.
        if (Schema::hasTable('feature_flags')) {
            DB::table('feature_flags')
                ->whereIn('key', ['enable_ai_travel_planner', 'enable_module_travel_planner'])
                ->delete();
        }
    }

    public function down(): void
    {
        // Schema only: deleted travel plans and settings are not restored.
        if (Schema::hasTable('households') && ! Schema::hasColumn('households', 'travel_planner_enabled')) {
            Schema::table('households', function (Blueprint $table) {
                $table->boolean('travel_planner_enabled')->default(false);
            });
        }

        if (! Schema::hasTable('travel_plans')) {
            Schema::create('travel_plans', function (Blueprint $table) {
                $table->id();
                $table->foreignId('household_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->foreignId('wallet_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('saving_id')->nullable()->constrained()->nullOnDelete();
                $table->string('destination');
                $table->string('origin_location')->nullable();
                $table->unsignedSmallInteger('duration_days');
                $table->unsignedSmallInteger('travelers_count')->default(1);
                $table->decimal('total_budget', 14, 2);
                $table->date('target_date')->nullable();
                $table->string('trip_style', 32)->default('mixed');
                $table->string('accommodation_preference', 32)->default('mixed');
                $table->string('transport_mode', 32)->default('mixed');
                $table->boolean('transport_already_booked')->default(false);
                $table->boolean('accommodation_already_booked')->default(false);
                $table->decimal('car_fuel_consumption_l100', 5, 2)->nullable();
                $table->json('plan_payload');
                $table->json('input_payload')->nullable();
                $table->json('financial_context')->nullable();
                $table->timestamps();

                $table->index(['household_id', 'created_at']);
            });
        }

        if (Schema::hasTable('savings') && ! Schema::hasColumn('savings', 'travel_plan_id')) {
            Schema::table('savings', function (Blueprint $table) {
                $table->foreignId('travel_plan_id')->nullable()->constrained('travel_plans')->nullOnDelete();
            });
        }
    }
};
