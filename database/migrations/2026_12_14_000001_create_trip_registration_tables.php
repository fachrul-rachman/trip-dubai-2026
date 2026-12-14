<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admins', function (Blueprint $table): void {
            $table->id();
            $table->string('phone', 24)->unique();
            $table->string('password');
            $table->timestampsTz();
        });

        Schema::create('reward_eligibilities', function (Blueprint $table): void {
            $table->id();
            $table->string('agency_code')->unique();
            $table->string('owner_name');
            $table->string('position', 3);
            $table->integer('allocation');
            $table->timestampsTz();
        });

        Schema::create('program_settings', function (Blueprint $table): void {
            $table->smallInteger('id')->primary()->default(1);
            $table->timestampTz('opens_at')->nullable();
            $table->timestampTz('closes_at')->nullable();
            $table->bigInteger('dubai_price');
            $table->bigInteger('umrah_extension_price');
            $table->bigInteger('reward_subsidy');
            $table->string('bank_name')->nullable();
            $table->text('bank_account')->nullable();
            $table->string('bank_holder')->nullable();
            $table->string('support_contact')->nullable();
            $table->timestampsTz();
        });

        Schema::create('registration_drafts', function (Blueprint $table): void {
            $table->id();
            $table->string('token_digest', 64)->unique();
            $table->string('agency_code')->index();
            $table->foreignId('reward_eligibility_id')->nullable()->constrained('reward_eligibilities');
            $table->string('position', 3)->nullable();
            $table->text('whatsapp_contact')->nullable();
            $table->timestampTz('expires_at')->index();
            $table->timestampTz('payment_locked_at')->nullable();
            $table->jsonb('locked_quote')->nullable();
            $table->text('locked_bank_account')->nullable();
            $table->timestampsTz();
        });

        Schema::create('registrations', function (Blueprint $table): void {
            $table->id();
            $table->string('reference')->unique();
            $table->string('submission_token_digest', 64)->unique();
            $table->string('agency_code');
            $table->foreignId('reward_eligibility_id')->nullable()->constrained('reward_eligibilities');
            $table->text('owner_name');
            $table->string('position', 3);
            $table->text('whatsapp_contact');
            $table->integer('reward_allocation');
            $table->bigInteger('payable_total');
            $table->jsonb('quote');
            $table->text('bank_account')->nullable();
            $table->boolean('active')->default(true);
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('admins');
            $table->text('cancellation_reason')->nullable();
            $table->timestampsTz();

            $table->unique(['id', 'active']);
        });

        Schema::create('participants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('registration_draft_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('registration_id')->nullable();
            $table->boolean('registration_active')->nullable();
            $table->integer('slot');
            $table->string('category', 11);
            $table->string('trip', 11)->nullable();
            $table->text('name')->nullable();
            $table->text('nik')->nullable();
            $table->string('nik_index', 64)->nullable();
            $table->text('kk_number')->nullable();
            $table->text('passport_number')->nullable();
            $table->string('passport_index', 64)->nullable();
            $table->timestampsTz();

            $table->unique(['registration_draft_id', 'slot']);
            $table->unique(['registration_id', 'slot']);
            $table->foreign(['registration_id', 'registration_active'], 'participants_registration_status_fk')
                ->references(['id', 'active'])->on('registrations')->cascadeOnUpdate();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE reward_eligibilities ADD CONSTRAINT reward_eligibilities_rules CHECK (
                agency_code COLLATE "C" ~ '^AZHR[!-~]+$' AND agency_code = upper(agency_code COLLATE "C")
                AND owner_name <> '' AND position IN ('MP', 'MD', 'RD', 'BDD') AND allocation > 0
            );
            ALTER TABLE program_settings ADD CONSTRAINT program_settings_rules CHECK (
                id = 1 AND dubai_price >= 0 AND umrah_extension_price >= dubai_price
                AND reward_subsidy = dubai_price
                AND ((opens_at IS NULL AND closes_at IS NULL)
                    OR (opens_at IS NOT NULL AND closes_at IS NOT NULL AND opens_at < closes_at))
            );
            ALTER TABLE registration_drafts ADD CONSTRAINT registration_drafts_rules CHECK (
                agency_code COLLATE "C" ~ '^AZHR[!-~]+$' AND agency_code = upper(agency_code COLLATE "C")
                AND (position IS NULL OR position IN ('MP', 'MD', 'RD', 'BDD'))
                AND (payment_locked_at IS NULL AND locked_quote IS NULL AND locked_bank_account IS NULL
                    OR payment_locked_at IS NOT NULL AND locked_quote IS NOT NULL AND locked_bank_account IS NOT NULL)
            );
            ALTER TABLE registrations ADD CONSTRAINT registrations_rules CHECK (
                agency_code COLLATE "C" ~ '^AZHR[!-~]+$' AND agency_code = upper(agency_code COLLATE "C")
                AND position IN ('MP', 'MD', 'RD', 'BDD') AND payable_total >= 0
                AND (reward_allocation = 0 AND reward_eligibility_id IS NULL
                    OR reward_allocation > 0 AND reward_eligibility_id IS NOT NULL)
                AND ((payable_total = 0 AND bank_account IS NULL) OR (payable_total > 0 AND bank_account IS NOT NULL))
                AND (active AND cancelled_at IS NULL AND cancelled_by IS NULL AND cancellation_reason IS NULL
                    OR NOT active AND cancelled_at IS NOT NULL AND cancelled_by IS NOT NULL
                        AND cancellation_reason IS NOT NULL AND btrim(cancellation_reason) <> '')
            );
            ALTER TABLE participants ADD CONSTRAINT participants_rules CHECK (
                slot > 0 AND category IN ('reward', 'self_funded')
                AND (trip IS NULL OR trip IN ('dubai', 'dubai_umrah'))
                AND ((nik IS NULL) = (nik_index IS NULL))
                AND ((passport_number IS NULL) = (passport_index IS NULL))
                AND (registration_draft_id IS NOT NULL AND registration_id IS NULL AND registration_active IS NULL
                    OR registration_draft_id IS NULL AND registration_id IS NOT NULL AND registration_active IS NOT NULL
                        AND trip IS NOT NULL AND name IS NOT NULL AND nik IS NOT NULL
                        AND kk_number IS NOT NULL AND passport_number IS NOT NULL)
            );
            CREATE UNIQUE INDEX registrations_active_agency_unique ON registrations (agency_code) WHERE active;
            CREATE UNIQUE INDEX participants_active_nik_unique ON participants (nik_index) WHERE registration_active;
            CREATE UNIQUE INDEX participants_active_passport_unique ON participants (passport_index) WHERE registration_active;
            SQL);

        DB::table('program_settings')->insert([
            'dubai_price' => 25000000,
            'umrah_extension_price' => 34000000,
            'reward_subsidy' => 25000000,
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('participants');
        Schema::dropIfExists('registrations');
        Schema::dropIfExists('registration_drafts');
        Schema::dropIfExists('program_settings');
        Schema::dropIfExists('reward_eligibilities');
        Schema::dropIfExists('admins');
    }
};
