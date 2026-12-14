<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive only: insurance coverage figures (fedezeti összeg, pótlási
 * érték, jövedelemalap az életbiztosítás jövedelemszorzójához) and the
 * tax-advantaged savings tag (önkéntes nyugdíj / egészségpénztár /
 * NYESZ). All nullable — existing rows keep working, missing values
 * stay missing (the UI asks for them instead of inventing numbers).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurance_policies', function (Blueprint $table) {
            $table->decimal('coverage_amount', 15, 2)->nullable()->after('fund_value');
            $table->decimal('replacement_value', 15, 2)->nullable()->after('coverage_amount');
            $table->decimal('annual_income', 15, 2)->nullable()->after('replacement_value');
        });

        Schema::table('savings', function (Blueprint $table) {
            $table->string('tax_advantage_type', 32)->nullable()->after('count_in_savings');
        });
    }

    public function down(): void
    {
        Schema::table('insurance_policies', function (Blueprint $table) {
            $table->dropColumn(['coverage_amount', 'replacement_value', 'annual_income']);
        });

        Schema::table('savings', function (Blueprint $table) {
            $table->dropColumn('tax_advantage_type');
        });
    }
};
