<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Queue;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use MyBeast\Errors\Laravel\Capture\SpoolSink;
use MyBeast\Errors\Laravel\Transport\Flusher;
use Throwable;

/**
 * A job's own error leaves before the worker goes for the next job. Laravel reports a failed job's exception after
 * the job's last event (JobProcessed, JobFailed and JobAttempted have all fired by then), so the send after each job
 * came too early for it: it went with the end of the next job, or the minutely flush - and on a worker with no
 * scheduler and a quiet queue, the error of a job that failed for good waited for the next job. The worker's loop
 * fires Looping before each pop, its sleeps between empty pops too: this sends then what this process captured since.
 * Nothing is read when nothing waits - a flag in memory (SpoolSink) -, and nothing is asked of a service that is
 * away (Flusher::flushIfPending).
 */
final class SendBeforeNextJob
{
    public static function listen(Application $app): void
    {
        // Returns nothing: the worker asks Looping's listeners with until(), and anything but null would stop the
        // ones after this one (false would pause the worker).
        Event::listen(Looping::class, static function () use ($app): void {
            try {
                if ($app->make(SpoolSink::class)->pending()) {
                    $app->make(Flusher::class)->flushIfPending();
                }
            } catch (Throwable) {
                // The next flush will get it.
            }
        });
    }
}
