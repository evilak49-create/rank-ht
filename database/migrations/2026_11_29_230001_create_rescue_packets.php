<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rescue_fund_settings', function (Blueprint $table): void {
            $table->boolean('packet_enabled')->default(false);
        });
        DB::table('rescue_fund_settings')->update(['packet_enabled' => DB::raw('enabled'), 'enabled' => false]);

        Schema::create('rescue_packets', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('member_id');
            $table->unsignedBigInteger('platform_id');
            $table->unsignedBigInteger('platform_binding_id');
            $table->string('platform_name');
            $table->unsignedBigInteger('point_quote_id')->unique();
            $table->date('business_day');
            $table->unsignedBigInteger('amount_cents');
            $table->json('calculation');
            $table->timestamp('release_at')->nullable()->index();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('rain_seen_at')->nullable();
            $table->timestamps();
            $table->unique(['member_id', 'platform_id', 'business_day'], 'rescue_packets_member_platform_day');
            $table->index(['member_id', 'business_day', 'release_at'], 'rescue_packets_member_batch');
            $table->index(['member_id', 'release_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rescue_packets');
        DB::table('rescue_fund_settings')->update(['enabled' => DB::raw('packet_enabled')]);
        Schema::table('rescue_fund_settings', fn (Blueprint $table) => $table->dropColumn('packet_enabled'));
    }
};
