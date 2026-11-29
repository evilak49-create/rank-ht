<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pix_events', fn (Blueprint $table) => $table->uuid('payout_number')->nullable());
    }

    public function down(): void
    {
        Schema::table('pix_events', fn (Blueprint $table) => $table->dropColumn('payout_number'));
    }
};
