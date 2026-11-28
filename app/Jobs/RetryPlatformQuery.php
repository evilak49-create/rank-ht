<?php

namespace App\Jobs;

use App\Platforms\PlatformAdministration;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RetryPlatformQuery implements ShouldQueue
{
    use Queueable;

    public const DELAY_SECONDS = 15;

    public int $tries = 8;

    public function __construct(public readonly int $platformId, public readonly string $token) {}

    public function handle(PlatformAdministration $platforms): void
    {
        if ($platforms->retryQueryHealth($this->platformId, $this->token)) {
            $this->release(self::DELAY_SECONDS);
        }
    }

    public function failed(): void
    {
        app(PlatformAdministration::class)->cancelQueryRetry($this->platformId, $this->token);
    }
}
