<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive only: unified utilities + meters agent.
 *
 * - utility_services: one row per utility contract/service (a household
 *   may have several properties, meters and contracts). Sensitive
 *   contract details live in encrypted_payload (household cipher), like
 *   utility bills and meters; only household_id + service_type are
 *   plain columns.
 * - utility_document_extractions: pending AI-extracted utility bill
 *   documents, mirroring ai_receipt_extractions. Extracted field values
 *   are not persisted; only the private stored file is.
 * - utility_agent_tasks: deterministic agent findings with a stable
 *   fingerprint per household (dedupe). Title/summary/amounts live in
 *   encrypted_payload.
 * - utility_agent_reminders: reminders created by approving a task
 *   (undo deletes them).
 * - utility_tariff_rules + utility_tariff_source_checks: versioned,
 *   source-backed tariff/regulation registry and its hash-check log.
 * - Link columns on utilities/meters are plain nullable ids (no FK
 *   constraint, so the migration is reversible on SQLite too); deleting
 *   a service nulls the links in code and never deletes bills/meters.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('utility_services')) {
            Schema::create('utility_services', function (Blueprint $table) {
                $table->id();
                $table->foreignId('household_id')->constrained()->cascadeOnDelete();
                // gas | water | electricity | solar | other
                $table->string('service_type', 32)->default('other');
                $table->longText('encrypted_payload')->nullable();
                $table->timestamps();
                $table->index(['household_id', 'service_type']);
            });
        }

        if (! Schema::hasTable('utility_document_extractions')) {
            Schema::create('utility_document_extractions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('household_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('attachment_id')->nullable()->constrained('attachments')->nullOnDelete();
                $table->unsignedBigInteger('utility_id')->nullable()->index();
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

        if (! Schema::hasTable('utility_agent_tasks')) {
            Schema::create('utility_agent_tasks', function (Blueprint $table) {
                $table->id();
                $table->foreignId('household_id')->constrained()->cascadeOnDelete();
                $table->unsignedBigInteger('utility_service_id')->nullable()->index();
                $table->string('type', 64);
                $table->string('fingerprint', 64);
                // open | approved | dismissed | snoozed
                $table->string('status', 32)->default('open');
                $table->longText('encrypted_payload')->nullable();
                $table->timestamp('snoozed_until')->nullable();
                $table->unsignedBigInteger('decided_by')->nullable();
                $table->timestamp('decided_at')->nullable();
                $table->timestamp('pushed_at')->nullable();
                $table->timestamps();
                $table->unique(['household_id', 'fingerprint']);
                $table->index(['household_id', 'status']);
            });
        }

        if (! Schema::hasTable('utility_agent_reminders')) {
            Schema::create('utility_agent_reminders', function (Blueprint $table) {
                $table->id();
                $table->foreignId('household_id')->constrained()->cascadeOnDelete();
                $table->unsignedBigInteger('utility_service_id')->nullable()->index();
                $table->unsignedBigInteger('utility_agent_task_id')->nullable()->index();
                $table->longText('encrypted_payload')->nullable();
                $table->timestamp('remind_at')->nullable();
                // active | done
                $table->string('status', 32)->default('active');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('utility_tariff_rules')) {
            Schema::create('utility_tariff_rules', function (Blueprint $table) {
                $table->id();
                $table->string('country', 2)->default('HU');
                $table->string('service_type', 32);
                $table->string('provider_name')->nullable();
                $table->string('contract_type', 64)->nullable();
                $table->string('tariff_name');
                $table->date('effective_from');
                $table->date('effective_to')->nullable();
                // active | announced | expired
                $table->string('status', 32)->default('active');
                $table->string('source_name');
                $table->string('source_url', 1024);
                $table->string('source_hash', 64)->nullable();
                $table->timestamp('last_checked_at')->nullable();
                $table->json('values')->nullable();
                $table->string('registry_key', 64)->unique();
                $table->timestamps();
                $table->index(['country', 'service_type', 'effective_from']);
            });
        }

        if (! Schema::hasTable('utility_tariff_source_checks')) {
            Schema::create('utility_tariff_source_checks', function (Blueprint $table) {
                $table->id();
                $table->foreignId('utility_tariff_rule_id')->constrained('utility_tariff_rules')->cascadeOnDelete();
                $table->string('source_url', 1024);
                $table->string('content_hash', 64)->nullable();
                // unchanged | changed | unavailable | first_seen
                $table->string('status', 32);
                $table->timestamp('checked_at');
                $table->timestamps();
            });
        }

        if (Schema::hasTable('utilities')) {
            Schema::table('utilities', function (Blueprint $table) {
                if (! Schema::hasColumn('utilities', 'utility_service_id')) {
                    $table->unsignedBigInteger('utility_service_id')->nullable()->index();
                }
                if (! Schema::hasColumn('utilities', 'meter_id')) {
                    $table->unsignedBigInteger('meter_id')->nullable()->index();
                }
                if (! Schema::hasColumn('utilities', 'utility_document_extraction_id')) {
                    $table->unsignedBigInteger('utility_document_extraction_id')->nullable()->index();
                }
            });
        }

        if (Schema::hasTable('meters') && ! Schema::hasColumn('meters', 'utility_service_id')) {
            Schema::table('meters', function (Blueprint $table) {
                $table->unsignedBigInteger('utility_service_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('meters') && Schema::hasColumn('meters', 'utility_service_id')) {
            Schema::table('meters', function (Blueprint $table) {
                $table->dropIndex(['utility_service_id']);
                $table->dropColumn('utility_service_id');
            });
        }

        if (Schema::hasTable('utilities')) {
            $columns = array_values(array_filter(
                ['utility_service_id', 'meter_id', 'utility_document_extraction_id'],
                fn (string $column) => Schema::hasColumn('utilities', $column),
            ));
            if ($columns !== []) {
                Schema::table('utilities', function (Blueprint $table) use ($columns) {
                    foreach ($columns as $column) {
                        $table->dropIndex([$column]);
                    }
                    $table->dropColumn($columns);
                });
            }
        }

        Schema::dropIfExists('utility_tariff_source_checks');
        Schema::dropIfExists('utility_tariff_rules');
        Schema::dropIfExists('utility_agent_reminders');
        Schema::dropIfExists('utility_agent_tasks');
        Schema::dropIfExists('utility_document_extractions');
        Schema::dropIfExists('utility_services');
    }
};
