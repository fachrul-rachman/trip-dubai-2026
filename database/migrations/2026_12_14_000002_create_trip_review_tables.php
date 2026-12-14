<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('participant_id')->nullable()->constrained();
            $table->foreignId('registration_draft_id')->nullable()->constrained();
            $table->foreignId('registration_id')->nullable()->constrained();
            $table->string('type', 16);
            $table->string('object_key')->unique();
            $table->integer('version')->default(1);
            $table->string('ai_status', 16)->default('pending');
            $table->string('ai_model')->nullable();
            $table->string('ai_reason')->nullable();
            $table->text('correction_message')->nullable();
            $table->timestampTz('ai_checked_at')->nullable();
            $table->timestampsTz();

            $table->unique(['participant_id', 'type']);
            $table->unique('registration_draft_id');
            $table->unique('registration_id');
        });

        Schema::create('document_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('document_id')->unique()->constrained();
            $table->foreignId('admin_id')->constrained();
            $table->integer('document_version');
            $table->boolean('checked');
            $table->text('notes')->nullable();
            $table->timestampsTz();
        });

        Schema::create('bank_reconciliations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('registration_id')->unique()->constrained();
            $table->foreignId('admin_id')->constrained();
            $table->string('transaction_reference')->unique();
            $table->bigInteger('matched_amount');
            $table->timestampTz('bank_credited_at');
            $table->text('notes')->nullable();
            $table->timestampsTz();
        });

        Schema::create('audit_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('admin_id')->nullable()->constrained();
            $table->string('action');
            $table->string('subject_type');
            $table->unsignedBigInteger('subject_id');
            $table->jsonb('details')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['subject_type', 'subject_id']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE documents ADD CONSTRAINT documents_rules CHECK (
                version > 0 AND ai_status IN ('pending', 'processing', 'valid', 'invalid', 'manual_review')
                AND num_nonnulls(participant_id, registration_draft_id, registration_id) = 1
                AND (participant_id IS NOT NULL AND type IN ('ktp', 'kk', 'passport')
                    OR participant_id IS NULL AND type = 'transfer_proof')
            );
            ALTER TABLE document_reviews ADD CONSTRAINT document_reviews_positive_version CHECK (document_version > 0);
            ALTER TABLE bank_reconciliations ADD CONSTRAINT bank_reconciliations_rules CHECK (
                matched_amount > 0 AND btrim(transaction_reference) <> ''
            );
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_events');
        Schema::dropIfExists('bank_reconciliations');
        Schema::dropIfExists('document_reviews');
        Schema::dropIfExists('documents');
    }
};
