<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registration_drafts', function (Blueprint $table): void {
            $table->date('transfer_date')->nullable();
            $table->jsonb('previous_transfer_dates')->nullable();
        });
        Schema::table('documents', function (Blueprint $table): void {
            $table->date('transfer_date')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('documents', fn (Blueprint $table) => $table->dropColumn('transfer_date'));
        Schema::table('registration_drafts', fn (Blueprint $table) => $table->dropColumn(['transfer_date', 'previous_transfer_dates']));
    }
};
