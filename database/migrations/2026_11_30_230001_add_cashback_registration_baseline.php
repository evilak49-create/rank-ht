<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_bindings', fn (Blueprint $table) => $table->json('cashback_registration_baseline')->nullable());
    }

    public function down(): void
    {
        Schema::table('platform_bindings', fn (Blueprint $table) => $table->dropColumn('cashback_registration_baseline'));
    }
};
