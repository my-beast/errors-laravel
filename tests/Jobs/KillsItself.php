<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tests\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;

/** Dies as a process the kernel's out-of-memory killer took: SIGKILL, no shutdown, no word. */
final class KillsItself implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function handle(): void
    {
        Log::info('Reading the feed');
        posix_kill((int) getmypid(), SIGKILL);
        sleep(5);
    }
}
