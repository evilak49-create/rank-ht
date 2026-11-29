<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('admin_totp_required')->default(false);
            $table->text('admin_totp_secret')->nullable();
            $table->json('admin_allowed_ips')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['admin_totp_required', 'admin_totp_secret', 'admin_allowed_ips']));
    }
};
