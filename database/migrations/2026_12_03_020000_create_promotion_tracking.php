<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('promotion_channels', function (Blueprint $table): void {
            $table->string('meta_pixel_id', 32)->nullable();
            $table->string('kwai_pixel_id', 64)->nullable();
            $table->text('kwai_access_token')->nullable();
        });
        Schema::create('promotion_clicks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('promotion_channel_id')->constrained()->restrictOnDelete();
            $table->char('fingerprint', 64);
            $table->text('kwai_click_id')->nullable();
            $table->string('meta_pixel_id', 32)->nullable();
            $table->string('kwai_pixel_id', 64)->nullable();
            $table->timestamp('created_at');
            $table->unique(['promotion_channel_id', 'fingerprint']);
        });
        Schema::table('members', function (Blueprint $table): void {
            $table->foreignUuid('promotion_click_id')->nullable()->constrained()->nullOnDelete();
        });
        Schema::create('promotion_conversion_events', function (Blueprint $table): void {
            $table->string('id', 80)->primary();
            $table->foreignUuid('promotion_click_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->unsignedBigInteger('amount_cents')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('meta_queued_at')->nullable();
            $table->timestamp('kwai_next_attempt_at')->nullable()->index();
            $table->unsignedTinyInteger('kwai_attempts')->default(0);
            $table->timestamp('kwai_sent_at')->nullable();
            $table->index(['member_id', 'meta_queued_at', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promotion_conversion_events');
        Schema::table('members', fn (Blueprint $table) => $table->dropConstrainedForeignId('promotion_click_id'));
        Schema::dropIfExists('promotion_clicks');
        Schema::table('promotion_channels', fn (Blueprint $table) => $table->dropColumn(['meta_pixel_id', 'kwai_pixel_id', 'kwai_access_token']));
    }
};
