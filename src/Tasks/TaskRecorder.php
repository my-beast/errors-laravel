<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Tasks;

use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Str;
use MyBeast\Errors\Laravel\Capture\Scrubber;
use MyBeast\Errors\Laravel\Capture\Spool;
use Throwable;
use WeakMap;

/**
 * What the scheduler ran, as it ran it: each task's run - when it started, how long it took, how it ended - goes
 * into a spool of its own, and the SDK's minutely flush sends them (Transport\TaskFlusher). The service then knows
 * every task by its cron line, and says so when one did not run, failed, or keeps being skipped: with nothing to
 * write in the host's schedule, and no heartbeat to set up per task.
 *
 * Laravel says a task finished and then, when its exit code is not 0, that it failed: the second word is about the
 * run the first one wrote, so it rewrites that run instead of adding one.
 */
final class TaskRecorder
{
    /** @var WeakMap<Event, float> when each started */
    private WeakMap $started;

    /** @var WeakMap<Event, array{file: string, run: array<string, mixed>}> the run written last for each */
    private WeakMap $written;

    /** @var WeakMap<Event, int> the minute a repeating task's good run was last noted in */
    private WeakMap $minute;

    public function __construct(
        private readonly Spool $spool,
        private readonly string $basePath,
        private readonly ?string $timezone,
    ) {
        $this->started = new WeakMap;
        $this->written = new WeakMap;
        $this->minute = new WeakMap;
    }

    public function starting(ScheduledTaskStarting $event): void
    {
        $this->started[$event->task] = microtime(true);
        // A new run: a failure said from here on is this one's, not the one written before.
        unset($this->written[$event->task]);
    }

    public function finished(ScheduledTaskFinished $event): void
    {
        $task = $event->task;

        if (TaskIdentity::ours($task)) {
            return;
        }

        // A task sent to the background has only begun: how it ends is another process's word (backgroundFinished).
        $background = (bool) $task->runInBackground;
        $exit = $background ? null : (is_int($task->exitCode) ? $task->exitCode : null);

        // One that repeats within the minute (`->everyFiveSeconds()`) is noted once a minute while it goes well:
        // its cron line is the minute's, and so is what the service expects of it. Every failure is noted.
        if (($task->repeatSeconds ?? 0) > 0 && ($exit === null || $exit === 0)) {
            $minute = (int) floor(time() / 60);

            if (($this->minute[$task] ?? null) === $minute) {
                return;
            }

            $this->minute[$task] = $minute;
        }

        $this->write($task, [
            'duration_ms' => $background ? null : round(max(0.0, $event->runtime) * 1000, 1),
            'outcome' => $exit !== null && $exit !== 0 ? 'failed' : 'ok',
            'exit_code' => $exit,
        ]);
    }

    public function failed(ScheduledTaskFailed $event): void
    {
        $task = $event->task;

        if (TaskIdentity::ours($task)) {
            return;
        }

        $error = ['class' => mb_substr($event->exception::class, 0, 255), 'message' => Scrubber::text($event->exception->getMessage(), 500)];
        $exit = is_int($task->exitCode) && $task->exitCode !== 0 ? $task->exitCode : null;

        if (isset($this->written[$task])) {
            // The run just written as finished: it failed.
            $this->rewrite($task, ['outcome' => 'failed', 'exit_code' => $exit, 'error' => $error]);

            return;
        }

        $this->write($task, [
            'duration_ms' => isset($this->started[$task]) ? round((microtime(true) - $this->started[$task]) * 1000, 1) : null,
            'outcome' => 'failed',
            'exit_code' => $exit,
            'error' => $error,
        ]);
    }

    public function skipped(ScheduledTaskSkipped $event): void
    {
        if (! TaskIdentity::ours($event->task)) {
            $this->write($event->task, ['duration_ms' => null, 'outcome' => 'skipped', 'exit_code' => null], at: microtime(true));
        }
    }

    /** A background task ended, in the process that finishes it: only a failure is news - its start was written. */
    public function backgroundFinished(ScheduledBackgroundTaskFinished $event): void
    {
        $task = $event->task;

        if (TaskIdentity::ours($task) || ! is_int($task->exitCode) || $task->exitCode === 0) {
            return;
        }

        $this->write($task, ['duration_ms' => null, 'outcome' => 'failed', 'exit_code' => $task->exitCode], at: microtime(true));
    }

    /** @param  array<string, mixed>  $facts */
    private function write(Event $task, array $facts, ?float $at = null): void
    {
        try {
            $identity = TaskIdentity::of($task, $this->basePath, $this->timezone);
            $at ??= $this->started[$task] ?? microtime(true);
            $run = [
                'id' => (string) Str::uuid7(),
                'key' => $identity['key'],
                'name' => $identity['name'],
                'cron' => $identity['cron'],
                'timezone' => $identity['timezone'],
                'started_at' => gmdate('Y-m-d\TH:i:s', (int) $at).sprintf('.%03d', (int) (($at - floor($at)) * 1000)).'+00:00',
            ] + $facts;

            $file = $this->spool->put($run);

            if ($file !== null) {
                $this->written[$task] = ['file' => $file, 'run' => $run];
            }

            unset($this->started[$task]);
        } catch (Throwable) {
            // Watching a task never breaks it.
        }
    }

    /** @param  array<string, mixed>  $facts */
    private function rewrite(Event $task, array $facts): void
    {
        try {
            $written = $this->written[$task];
            $this->spool->replace($written['file'], array_merge($written['run'], $facts));
            unset($this->written[$task]);
        } catch (Throwable) {
            // As above.
        }
    }
}
