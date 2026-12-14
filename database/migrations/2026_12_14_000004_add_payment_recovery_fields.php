<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registration_drafts', function (Blueprint $table): void {
            $table->string('payment_reference', 24)->nullable()->unique();
            $table->timestampTz('payment_hold_at')->nullable();
            $table->timestampTz('exception_until')->nullable();
            $table->foreignId('exception_admin_id')->nullable()->constrained('admins');
        });

        Schema::create('payment_draft_recoveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('registration_draft_id')->constrained()->cascadeOnDelete();
            $table->foreignId('admin_id')->constrained();
            $table->string('token_digest', 64)->unique();
            $table->timestampTz('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_draft_recoveries');
        Schema::table('registration_drafts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('exception_admin_id');
            $table->dropColumn(['payment_reference', 'payment_hold_at', 'exception_until']);
        });
    }
};
