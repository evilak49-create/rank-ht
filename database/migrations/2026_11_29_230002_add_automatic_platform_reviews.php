<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_review_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->boolean('enabled')->default(false);
            $table->unsignedTinyInteger('min_quantity')->default(1);
            $table->unsignedTinyInteger('max_quantity')->default(5);
            $table->text('requirements')->nullable();
            $table->foreignId('configured_by')->nullable()->constrained('users')->restrictOnDelete();
        });
        DB::table('platform_review_settings')->insert(['id' => 1]);

        Schema::table('platform_review_batches', function (Blueprint $table): void {
            $table->date('automatic_date')->nullable();
            $table->unique(['platform_id', 'automatic_date']);
        });
    }

    public function down(): void
    {
        Schema::table('platform_review_batches', function (Blueprint $table): void {
            $table->dropUnique(['platform_id', 'automatic_date']);
            $table->dropColumn('automatic_date');
        });
        Schema::dropIfExists('platform_review_settings');
    }
};
