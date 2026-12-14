<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registration_drafts', function (Blueprint $table): void {
            $table->text('owner_name')->nullable();
            $table->integer('reward_allocation')->default(0);
            $table->boolean('has_extras')->nullable();
            $table->unsignedInteger('cursor')->default(1);
            $table->string('step', 16)->default('participants');
            $table->timestampTz('privacy_accepted_at')->nullable();
        });

        Schema::table('participants', function (Blueprint $table): void {
            $table->text('draft_input')->nullable();
        });

        Schema::create('trip_storage_objects', function (Blueprint $table): void {
            $table->string('object_key')->primary();
            $table->timestampTz('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trip_storage_objects');
        Schema::table('participants', fn (Blueprint $table) => $table->dropColumn('draft_input'));
        Schema::table('registration_drafts', fn (Blueprint $table) => $table->dropColumn([
            'owner_name', 'reward_allocation', 'has_extras', 'cursor', 'step', 'privacy_accepted_at',
        ]));
    }
};
