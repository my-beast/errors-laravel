<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Console;

use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use MyBeast\Errors\Laravel\Counts\Counting;
use MyBeast\Errors\Laravel\Errors;
use MyBeast\Errors\Laravel\Queue\DeadJobs;
use MyBeast\Errors\Laravel\Transport\CatchUp;
use MyBeast\Errors\Laravel\Transport\JobFlusher;
use MyBeast\Errors\Laravel\Transport\TaskFlusher;
use MyBeast\Errors\Laravel\Transport\TransportFailed;

/**
 * Every minute (registered on the scheduler, with --scheduled): whatever a request or job could not send in its
 * short try, the performance samples, and once an hour a check-in. Run by the scheduler it also says so beside the
 * spool, and the ends of requests then leave all of this to it (Transport\CatchUp).
 */
final class FlushCommand extends Command
{
    protected $signature = 'mybeast:errors-flush {--scheduled : Run by the scheduler - the SDK sets it on its own schedule line}';

    protected $description = 'Send the captured errors that wait in the spool to My Beast Errors';

    public function handle(Errors $errors, CatchUp $catchUp, TaskFlusher $tasks, Schedule $schedule, JobFlusher $jobs): int
    {
        if (! $errors->capturing()) {
            $this->line('My Beast errors is off (no URL or server secret): nothing to send.');

            return self::SUCCESS;
        }

        if (! $errors->sending()) {
            $this->line('My Beast errors sends nothing (MYBEAST_ERRORS_SENDS=nothing): its reports are in the record at home.');

            return self::SUCCESS;
        }

        $scheduled = (bool) $this->option('scheduled');

        if ($scheduled) {
            $catchUp->scheduled();
        }

        // Queued jobs whose process died with them: reported once, here as at a worker's start (Queue\DeadJobs).
        $this->laravel->make(DeadJobs::class)->sweep('flush');

        $this->info('Sent '.$errors->flush().' error event(s).');

        // Once an hour: "this environment can reach Errors" - so silence is not mistaken for health. Only the
        // scheduler's is a beat the service may expect again in an hour.
        if ($errors->checkInDue()) {
            try {
                $errors->checkIn(by: $scheduled ? 'schedule' : 'command');
            } catch (TransportFailed $e) {
                Log::warning('My Beast errors: could not check in - its errors may not be arriving either. php artisan mybeast:errors-test says why.', ['reason' => $e->getMessage()]);
            }
        }

        if ($errors->measuring()) {
            $this->info('Sent '.$errors->flushTransactions().' performance sample(s).');
        }

        // What the scheduler ran since the last minute - and, from the scheduler's own flush, what its schedule holds.
        $runs = $tasks->flush($scheduled ? $schedule : null);

        if ($runs > 0) {
            $this->info('Sent '.$runs.' scheduled task run(s).');
        }

        // The queued jobs that worked on a later try, for the issues their failed tries are in.
        $recovered = $jobs->flush();

        if ($recovered > 0) {
            $this->info('Sent '.$recovered.' note(s) of jobs that worked on a later try.');
        }

        // The minutes of exact counts that ended (Counts\Counter).
        $minutes = Counting::flush($this->laravel);

        if ($minutes > 0) {
            $this->info('Sent '.$minutes.' minute(s) of request and job counts.');
        }

        return self::SUCCESS;
    }
}
