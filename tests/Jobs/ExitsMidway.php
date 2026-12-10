<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tests\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;

/** Code (its own or a library's) that calls exit() in the middle of a job. */
final class ExitsMidway implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function handle(): void
    {
        Log::info('Leaving in the middle of the import');

        exit(3);
    }
}
