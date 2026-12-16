<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('program_settings', fn (Blueprint $table) => $table->bigInteger('reward_umrah_price')->default(10_500_000));
        DB::table('program_settings')->where('id', 1)->update([
            'dubai_price' => 25_750_000,
            'umrah_extension_price' => 35_500_000,
            'reward_subsidy' => 25_750_000,
        ]);
        DB::statement('ALTER TABLE program_settings ADD CONSTRAINT program_settings_reward_umrah_price CHECK (reward_umrah_price BETWEEN 0 AND umrah_extension_price)');
        Schema::table('participants', fn (Blueprint $table) => $table->text('gender')->nullable());
    }

    public function down(): void
    {
        Schema::table('participants', fn (Blueprint $table) => $table->dropColumn('gender'));
        Schema::table('program_settings', fn (Blueprint $table) => $table->dropColumn('reward_umrah_price'));
    }
};
