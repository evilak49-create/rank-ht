<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('promotion_visits', 'ip_fingerprint')) {
            Schema::table('promotion_visits', fn (Blueprint $table) => $table->char('ip_fingerprint', 64)->nullable());
        }
        if (! Schema::hasIndex('promotion_visits', 'promotion_visits_unique_ip')) {
            Schema::table('promotion_visits', fn (Blueprint $table) => $table
                ->unique(['promotion_channel_id', 'business_date', 'ip_fingerprint'], 'promotion_visits_unique_ip'));
        }
    }

    public function down(): void
    {
        Schema::table('promotion_visits', function (Blueprint $table): void {
            $table->dropUnique('promotion_visits_unique_ip');
            $table->dropColumn('ip_fingerprint');
        });
    }
};
