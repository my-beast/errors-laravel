<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Transport;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use MyBeast\Errors\Laravel\Capture\Spool;
use MyBeast\Errors\Laravel\Tasks\TaskIdentity;
use Throwable;

/**
 * Sends what the scheduler ran to POST /v1/tasks, from the SDK's minutely flush: the runs that wait in their spool,
 * and - when it changed, and once an hour - the whole schedule, so the service knows a task before its first run
 * and stops expecting one that left the schedule.
 */
final readonly class TaskFlusher
{
    private const BATCH = 200;

    /** What the schedule was when it was last sent: its hash, kept beside the runs. */
    private const SENT = 'schedule';

    public function __construct(
        private Spool $spool,
        private ?ServiceClient $client,
        private string $environment,
        private ?string $release,
        private string $basePath,
        private ?string $timezone,
        /** The app's own word for where it runs (APP_ENV): a schedule line may be for some of them only. */
        private string $appEnvironment,
        /** Which server's scheduler this is, by the name its errors carry (Capture\Server), or null for none. */
        private ?string $server,
    ) {}

    /** How many runs wait in the spool. */
    public function waiting(): int
    {
        return $this->client === null ? 0 : $this->spool->count();
    }

    /**
     * @param  Schedule|null  $schedule  the host's schedule, where this process has it (the scheduler's own flush)
     * @return int how many runs went out
     */
    public function flush(?Schedule $schedule = null, int $timeout = 15, int $maxBatches = 10): int
    {
        if ($this->client === null) {
            return 0;
        }

        $client = $this->client;
        $list = $schedule === null ? null : $this->changed($schedule);
        $head = array_filter(['environment' => $this->environment, 'release' => $this->release, 'host' => $this->server], fn (mixed $value): bool => $value !== null);
        $told = false;

        $sent = $this->spool->drain(function (array $runs) use ($client, $timeout, $head, $list, &$told): bool {
            try {
                // The schedule rides the first batch.
                $result = $client->sendTasks($head + ($list !== null && ! $told ? ['schedule' => $list['tasks']] : []) + ['runs' => $runs], $timeout);
                $told = true;
            } catch (TransportFailed $e) {
                Log::warning('My Beast errors: scheduled tasks\' runs wait in the spool', ['reason' => $e->getMessage()]);

                return false;
            }

            foreach ($result['refused'] ?? [] as $refused) {
                Log::warning('My Beast errors: the service refused a scheduled task\'s run', is_array($refused) ? $refused : []);
            }

            return true;
        }, self::BATCH, $maxBatches);

        // No run to send it with: the schedule alone.
        if ($list !== null && ! $told && $this->spool->count() === 0) {
            try {
                $client->sendTasks($head + ['schedule' => $list['tasks']], $timeout);
                $told = true;
            } catch (TransportFailed $e) {
                Log::warning('My Beast errors: could not send the schedule', ['reason' => $e->getMessage()]);
            }
        }

        if ($list !== null && $told) {
            $this->spool->setNote(self::SENT, $list['hash']);
            $this->spool->stamp(self::SENT);
        }

        return $sent;
    }

    /**
     * The schedule as the service takes it, when it is not what was sent last or an hour has passed since.
     *
     * @return array{tasks: list<array<string, mixed>>, hash: string}|null
     */
    private function changed(Schedule $schedule): ?array
    {
        try {
            $tasks = [];

            foreach ($schedule->events() as $task) {
                // A task this environment never runs (`->environments([...])`) is not expected here.
                if (! TaskIdentity::ours($task) && $task->runsInEnvironment($this->appEnvironment)) {
                    $identity = TaskIdentity::of($task, $this->basePath, $this->timezone);
                    $tasks[$identity['key']] = $identity;
                }
            }

            ksort($tasks);
            $tasks = array_slice(array_values($tasks), 0, 500);
            $hash = hash('sha256', (string) json_encode($tasks));
            $sent = $this->spool->note(self::SENT);
            $at = $this->spool->stamped(self::SENT);

            // An app with nothing on its schedule, and nothing ever said of one: there is nothing to say.
            if ($tasks === [] && $sent === null) {
                return null;
            }

            return $sent === $hash && $at !== null && $at > time() - 3600 ? null : ['tasks' => $tasks, 'hash' => $hash];
        } catch (Throwable) {
            return null;
        }
    }
}
