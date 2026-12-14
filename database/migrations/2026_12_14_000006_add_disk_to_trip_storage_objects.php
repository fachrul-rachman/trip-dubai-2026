<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trip_storage_objects', fn (Blueprint $table) => $table->string('disk', 16)->default('local'));
    }

    public function down(): void
    {
        Schema::table('trip_storage_objects', fn (Blueprint $table) => $table->dropColumn('disk'));
    }
};
