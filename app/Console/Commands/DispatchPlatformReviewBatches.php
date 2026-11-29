<?php

namespace App\Console\Commands;

use App\Jobs\GeneratePlatformReviewBatch;
use App\Models\PlatformReviewBatch;
use App\Platforms\PlatformReviewBatches;
use Illuminate\Console\Command;

class DispatchPlatformReviewBatches extends Command
{
    protected $signature = 'platform-reviews:dispatch';

    protected $description = 'Schedule automatic AI reviews and queue pending batches';

    public function handle(PlatformReviewBatches $batches): int
    {
        $batches->scheduleDaily();
        PlatformReviewBatch::query()->due()->select('id')
            ->eachById(fn (PlatformReviewBatch $batch) => GeneratePlatformReviewBatch::dispatch($batch->id));

        return self::SUCCESS;
    }
}
