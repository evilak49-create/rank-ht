<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('promotion_channels', 'meta_pixel_id')) {
            Schema::table('promotion_channels', fn (Blueprint $table) => $table->string('meta_pixel_id', 32)->nullable());
        }
        if (! Schema::hasColumn('promotion_channels', 'kwai_pixel_id')) {
            Schema::table('promotion_channels', fn (Blueprint $table) => $table->string('kwai_pixel_id', 64)->nullable());
        }
        if (! Schema::hasColumn('promotion_channels', 'kwai_access_token')) {
            Schema::table('promotion_channels', fn (Blueprint $table) => $table->text('kwai_access_token')->nullable());
        }
        if (! Schema::hasTable('promotion_clicks')) {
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
        }
        if (! Schema::hasColumn('members', 'promotion_click_id')) {
            Schema::table('members', function (Blueprint $table): void {
                $table->foreignUuid('promotion_click_id')->nullable()->constrained()->nullOnDelete();
            });
        }
        if (! Schema::hasTable('promotion_conversion_events')) {
            Schema::create('promotion_conversion_events', function (Blueprint $table): void {
                $table->string('id', 80)->primary();
                $table->foreignUuid('promotion_click_id')->constrained()->cascadeOnDelete();
                $table->foreignId('member_id')->nullable()->constrained()->cascadeOnDelete();
                $table->string('kind', 20);
                $table->unsignedBigInteger('amount_cents')->nullable();
                $table->timestamp('created_at');
                $table->timestamp('meta_queued_at')->nullable();
                $table->timestamp('kwai_next_attempt_at')->nullable();
                $table->unsignedTinyInteger('kwai_attempts')->default(0);
                $table->timestamp('kwai_sent_at')->nullable();
            });
        }
        if (! Schema::hasIndex('promotion_conversion_events', ['kwai_next_attempt_at'])) {
            Schema::table('promotion_conversion_events', fn (Blueprint $table) => $table->index('kwai_next_attempt_at', 'promotion_kwai_pending'));
        }
        if (! Schema::hasIndex('promotion_conversion_events', ['member_id', 'meta_queued_at', 'created_at'])) {
            Schema::table('promotion_conversion_events', fn (Blueprint $table) => $table->index(['member_id', 'meta_queued_at', 'created_at'], 'promotion_meta_pending'));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('promotion_conversion_events');
        Schema::table('members', fn (Blueprint $table) => $table->dropConstrainedForeignId('promotion_click_id'));
        Schema::dropIfExists('promotion_clicks');
        Schema::table('promotion_channels', fn (Blueprint $table) => $table->dropColumn(['meta_pixel_id', 'kwai_pixel_id', 'kwai_access_token']));
    }
};
