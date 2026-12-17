<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE program_settings DROP CONSTRAINT program_settings_rules;
            ALTER TABLE program_settings DROP CONSTRAINT program_settings_reward_umrah_price;
            ALTER TABLE program_settings ADD CONSTRAINT program_settings_rules CHECK (
                id = 1 AND dubai_price >= 0 AND umrah_extension_price >= dubai_price
                AND reward_subsidy >= 0
                AND ((opens_at IS NULL AND closes_at IS NULL)
                    OR (opens_at IS NOT NULL AND closes_at IS NOT NULL AND opens_at < closes_at))
            );
            SQL);

        DB::table('program_settings')->where('id', 1)->update(['reward_subsidy' => 25_000_000]);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE program_settings DROP CONSTRAINT program_settings_rules;
            UPDATE program_settings
                SET reward_subsidy = dubai_price,
                    reward_umrah_price = LEAST(reward_umrah_price, umrah_extension_price);
            ALTER TABLE program_settings ADD CONSTRAINT program_settings_rules CHECK (
                id = 1 AND dubai_price >= 0 AND umrah_extension_price >= dubai_price
                AND reward_subsidy = dubai_price
                AND ((opens_at IS NULL AND closes_at IS NULL)
                    OR (opens_at IS NOT NULL AND closes_at IS NOT NULL AND opens_at < closes_at))
            );
            ALTER TABLE program_settings ADD CONSTRAINT program_settings_reward_umrah_price
                CHECK (reward_umrah_price BETWEEN 0 AND umrah_extension_price);
            SQL);
    }
};
