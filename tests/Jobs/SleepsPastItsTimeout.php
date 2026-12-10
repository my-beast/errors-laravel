<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tests\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;

/** Runs longer than the worker's --timeout: the worker kills its own process. */
final class SleepsPastItsTimeout implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function handle(): void
    {
        Log::info('Building the yearly report');

        for ($i = 0; $i < 100; $i++) {
            usleep(100_000);
        }
    }
}
