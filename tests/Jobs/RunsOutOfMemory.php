<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tests\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/** Past PHP's own memory_limit: a fatal error Laravel reports - no silent death, and not one to report twice. */
final class RunsOutOfMemory implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function handle(): void
    {
        $rows = [];

        for ($i = 0; ; $i++) {
            $rows[] = ['id' => $i, 'name' => str_repeat('x', 40).$i];
        }
    }
}
