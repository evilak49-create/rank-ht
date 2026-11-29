<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('red_packet_rules', function (Blueprint $table): void {
            $table->json('invite_requirements')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('red_packet_rules', function (Blueprint $table): void {
            $table->dropColumn('invite_requirements');
        });
    }
};
