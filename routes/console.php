<?php

use App\Jobs\DispatchDailyCashback;
use App\Jobs\SyncPromotionRecharges;
use App\Models\PlatformBinding;
use App\Points\CashbackSchedule;
use App\Points\RescuePackets;
use App\Promotion\PromotionTracking;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Schedule::command('funds:dispatch')->everyMinute()->withoutOverlapping();
Schedule::command('pix:dispatch')->everyMinute()->withoutOverlapping();
Schedule::command('platform-reviews:dispatch')->everyMinute()->withoutOverlapping();

Artisan::command('promotion-events:send', function (): void {
    app(PromotionTracking::class)->sendPendingKwai();
})->purpose('Deliver pending Kwai ad events');

Schedule::command('promotion-events:send')->everyMinute()->withoutOverlapping()->runInBackground();

Artisan::command('cashback:dispatch', function (): void {
    $noon = CashbackSchedule::noon();
    if ($noon->isFuture()) {
        return;
    }
    $day = $noon->toDateString();
    PlatformBinding::query()
        ->where('created_at', '<=', $noon->utc())
        ->whereHas('platform', fn (Builder $platform) => $platform->available())
        ->whereHas('member', fn (Builder $member) => $member->whereNull('disabled_at'))
        ->whereDoesntHave('pointQuotes', fn (Builder $quotes) => $quotes->where('dispatch_day', $day))
        ->select('id')->chunkById(200, function ($bindings) use ($day): void {
            foreach ($bindings as $binding) {
                DispatchDailyCashback::dispatch($binding->id, $day);
            }
        });
})->purpose('Queue outstanding daily cash rebate settlements');

Schedule::command('cashback:dispatch')->everyFiveMinutes()
    ->timezone(CashbackSchedule::TIMEZONE)
    ->when(fn (): bool => ! CashbackSchedule::noon()->isFuture())
    ->withoutOverlapping();

Artisan::command('rescue-packets:dispatch', function (): void {
    app(RescuePackets::class)->schedule();
})->purpose('Schedule rescue packet releases');

Schedule::command('rescue-packets:dispatch')->everyMinute()->withoutOverlapping();

Artisan::command('promotion-recharges:dispatch', function (): void {
    PlatformBinding::query()
        ->whereHas('platform', fn (Builder $platform) => $platform->available())
        ->select('id')->chunkById(200, function ($bindings): void {
            foreach ($bindings as $binding) {
                SyncPromotionRecharges::dispatch($binding->id);
            }
        });
})->purpose('Sync partner deposits for all available platform bindings');

Schedule::command('promotion-recharges:dispatch')->cron('11 */6 * * *')->withoutOverlapping();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
