<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $name = 'WinwinPay';
        for ($suffix = 2; DB::table('pix_payout_channels')->where('name', $name)->exists(); $suffix++) {
            $name = 'WinwinPay ('.$suffix.')';
        }

        DB::table('pix_payout_channels')->insert([
            'name' => $name, 'driver' => 'winwinpay', 'enabled' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('pix_payout_channels')->where('driver', 'winwinpay')->whereNull('configuration')
            ->whereNotIn('id', DB::table('pix_withdrawals')->whereNotNull('payout_channel_id')->select('payout_channel_id'))
            ->delete();
    }
};
