<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['virtual_max_wager_multiplier_micros', 'virtual_max_rebate_percent_micros'] as $column) {
            if (! Schema::hasColumn('platforms', $column)) {
                Schema::table('platforms', fn (Blueprint $table) => $table->unsignedBigInteger($column)->nullable());
            }
        }

        $rule = DB::table('point_rules')->latest('id')->first([
            'virtual_max_wager_multiplier_micros', 'virtual_max_rebate_percent_micros',
        ]);
        if ($rule?->virtual_max_wager_multiplier_micros !== null || $rule?->virtual_max_rebate_percent_micros !== null) {
            DB::table('platforms')->whereNull('virtual_max_wager_multiplier_micros')->whereNull('virtual_max_rebate_percent_micros')
                ->update((array) $rule);
        }
    }

    public function down(): void
    {
        Schema::table('platforms', fn (Blueprint $table) => $table->dropColumn([
            'virtual_max_wager_multiplier_micros', 'virtual_max_rebate_percent_micros',
        ]));
    }
};
