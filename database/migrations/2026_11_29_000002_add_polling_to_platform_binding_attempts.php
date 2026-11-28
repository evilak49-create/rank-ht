<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_binding_attempts', function (Blueprint $table): void {
            $table->timestamp('poll_until')->nullable();
            $table->string('registration_phone', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('platform_binding_attempts', fn (Blueprint $table) => $table->dropColumn(['poll_until', 'registration_phone']));
    }
};
