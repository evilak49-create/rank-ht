<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_articles', static function (Blueprint $table): void {
            $table->json('translation_source')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('site_articles', static function (Blueprint $table): void {
            $table->dropColumn('translation_source');
        });
    }
};

