<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registration_drafts', fn (Blueprint $table) => $table->text('transfer_sender_name')->nullable());
        Schema::table('registrations', fn (Blueprint $table) => $table->text('transfer_sender_name')->nullable());
    }

    public function down(): void
    {
        Schema::table('registrations', fn (Blueprint $table) => $table->dropColumn('transfer_sender_name'));
        Schema::table('registration_drafts', fn (Blueprint $table) => $table->dropColumn('transfer_sender_name'));
    }
};
