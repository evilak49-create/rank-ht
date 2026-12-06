<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('promotion_channels', fn (Blueprint $table) => $table->foreignId('site_domain_id')
            ->nullable()->unique()->constrained()->restrictOnDelete());

        $channels = DB::table('promotion_channels')->whereNull('deleted_at')->whereNotNull('promotion_host')
            ->selectRaw('promotion_host, MIN(id) as channel_id')->groupBy('promotion_host')->havingRaw('COUNT(*) = 1');
        DB::table('site_domains')->where('site_domains.purpose', 'channel')
            ->joinSub($channels, 'channels', 'channels.promotion_host', '=', 'site_domains.host')
            ->get(['site_domains.id', 'channels.channel_id'])
            ->each(fn ($match) => DB::table('promotion_channels')->where('id', $match->channel_id)
                ->update(['site_domain_id' => $match->id]));
    }

    public function down(): void
    {
        Schema::table('promotion_channels', function (Blueprint $table): void {
            $table->dropForeign(['site_domain_id']);
            $table->dropUnique(['site_domain_id']);
            $table->dropColumn('site_domain_id');
        });
    }
};
