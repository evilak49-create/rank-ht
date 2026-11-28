<?php

namespace App\Jobs;

use App\Platforms\PlatformRegistration;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class PollPlatformRegistration implements ShouldQueue
{
    use Queueable;

    public const INTERVAL_SECONDS = 30;

    public int $tries = 20;

    public int $backoff = self::INTERVAL_SECONDS;

    public function __construct(public readonly int $attemptId) {}

    public function handle(PlatformRegistration $registration): void
    {
        $delay = $registration->poll($this->attemptId);
        if ($delay !== null) {
            $this->release($delay);
        }
    }
}
