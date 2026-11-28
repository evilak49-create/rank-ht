<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('red_packet_rules', function (Blueprint $table) {
            $table->unsignedInteger('daily_min_cents')->default(5);
            $table->unsignedInteger('daily_max_cents')->default(30);
        });
        Schema::create('red_packet_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_id')->constrained()->restrictOnDelete();
            $table->foreignId('red_packet_round_id')->constrained()->restrictOnDelete();
            $table->uuid('request_id');
            $table->string('kind', 8);
            $table->date('business_date')->nullable();
            $table->unsignedInteger('reward_cents');
            $table->timestamp('created_at');
            $table->unique(['member_id', 'kind', 'request_id']);
            $table->unique(['member_id', 'business_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('red_packet_claims');
        Schema::table('red_packet_rules', fn (Blueprint $table) => $table->dropColumn(['daily_min_cents', 'daily_max_cents']));
    }
};
