<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registration_drafts', function (Blueprint $table): void {
            $table->foreignId('amends_registration_id')->nullable()->constrained('registrations');
            $table->index('amends_registration_id');
            $table->unsignedInteger('original_count')->default(0);
            $table->string('original_digest', 64)->nullable();
        });
        Schema::create('registration_updates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('registration_id')->constrained();
            $table->string('token_digest', 64)->unique();
            $table->boolean('payable');
            $table->timestampsTz();
        });
        Schema::table('documents', function (Blueprint $table): void {
            $table->dropUnique(['object_key']);
            $table->index('object_key');
            $table->dropUnique(['registration_id']);
            $table->index('registration_id');
            $table->bigInteger('payment_amount')->nullable();
            $table->text('payment_account')->nullable();
            $table->text('payment_sender')->nullable();
        });
        DB::statement('ALTER TABLE documents DROP CONSTRAINT documents_rules');
        DB::statement('ALTER TABLE documents ALTER COLUMN type TYPE varchar(24)');
        DB::statement("ALTER TABLE documents ADD CONSTRAINT documents_rules CHECK (version > 0 AND ai_status IN ('pending','processing','valid','invalid','manual_review') AND num_nonnulls(participant_id, registration_draft_id, registration_id) = 1 AND (participant_id IS NOT NULL AND type IN ('ktp','kk','passport','birth_certificate','portrait') OR participant_id IS NULL AND type = 'transfer_proof'))");
    }
};
