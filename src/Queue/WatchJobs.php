<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Queue;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Event;
use MyBeast\Errors\Laravel\Capture\Breadcrumbs;
use MyBeast\Errors\Laravel\Capture\Contract;
use MyBeast\Errors\Laravel\Capture\ErrorReporter;
use MyBeast\Errors\Laravel\Capture\Release;
use MyBeast\Errors\Laravel\Capture\Server;
use MyBeast\Errors\Laravel\Errors;
use MyBeast\Errors\Laravel\Transport\Flusher;
use Throwable;
use WeakReference;

/**
 * A queued job whose process dies with it - out of memory by the kernel's or a container's count, past its --timeout,
 * stopped by a deploy that did not wait - leaves no exception and no log line. Each job a worker runs leaves a mark
 * while it runs (JobMarks), and a worker's start, a process's first job and the minutely flush report the marks whose
 * process is gone (DeadJobs). A later try of a job that died says so in what it reports (`context.job.died_before`):
 * Laravel's MaxAttemptsExceededException is how a job that kept dying ends.
 *
 * The queue's events are listened to by their names: the SDK requires no queue package, and older Laravel 12
 * releases have no JobAttempted or JobTimedOut. On the sync queue a job runs inside what queued it: no mark.
 * MYBEAST_ERRORS_DIED_JOBS=false: none of this.
 */
final class WatchJobs
{
    /** The watch a dying process asks (one shutdown function a process, however many apps a test suite boots). */
    private static ?WeakReference $current = null;

    private static bool $watchingShutdown = false;

    private bool $swept = false;

    /** The worker's own --timeout, --tries and --memory, when it said them (WorkerStarting). */
    private ?int $timeout = null;

    private ?int $tries = null;

    private ?int $memory = null;

    private ?float $container = null;

    private bool $readContainer = false;

    /** The last reference handed out when the running job started: a fatal error reported during it changes it. */
    private ?string $reportedBefore = null;

    private ?Breadcrumbs $breadcrumbs = null;

    private function __construct(
        private readonly Application $app,
        private readonly JobMarks $marks,
    ) {}

    public static function listen(Application $app): void
    {
        if ($app['config']->get('mybeast-errors.died_jobs', true) === false) {
            return;
        }

        $watch = new self($app, new JobMarks($app->make(DeadJobs::class)->directory()));
        $app->instance(JobMarks::class, $watch->marks);
        $app->instance(self::class, $watch);

        Event::listen('Illuminate\Queue\Events\WorkerStarting', fn (object $event) => $watch->workerStarting($event));
        Event::listen(JobProcessing::class, fn (JobProcessing $event) => $watch->jobStarting($event));

        // Ended in a way it could say so. Never on JobFailed: a worker fails a job that ran past its timeout on its
        // last try just before it kills itself, and that death is the one to report.
        Event::listen(['Illuminate\Queue\Events\JobAttempted', JobProcessed::class, JobExceptionOccurred::class], fn () => $watch->marks->finish());
        // Between two jobs: nothing of this process runs.
        Event::listen('Illuminate\Queue\Events\Looping', fn () => $watch->marks->finish());

        Event::listen('Illuminate\Queue\Events\JobTimedOut', fn (object $event) => $watch->timedOut($event));
        Event::listen('Illuminate\Queue\Events\WorkerInterrupted', fn (object $event) => $watch->interrupted($event));

        // The job's steps: the mark is written again now and then, with the time, its memory and what it did.
        $beat = fn () => $watch->marks->beat($watch->steps());
        Event::listen([QueryExecuted::class, MessageLogged::class, ResponseReceived::class, ConnectionFailed::class], $beat);

        self::$current = WeakReference::create($watch);

        if (! self::$watchingShutdown) {
            self::$watchingShutdown = true;
            register_shutdown_function(static fn () => self::$current?->get()?->processEnds());
        }
    }

    private function workerStarting(object $event): void
    {
        $options = $event->workerOptions ?? null;

        if (is_object($options)) {
            $this->timeout = is_numeric($options->timeout ?? null) && (int) $options->timeout > 0 ? (int) $options->timeout : null;
            $this->tries = is_numeric($options->maxTries ?? null) && (int) $options->maxTries > 0 ? (int) $options->maxTries : null;
            $this->memory = is_numeric($options->memory ?? null) && (int) $options->memory > 0 ? (int) $options->memory : null;
        }

        if ($this->sweep() === 0) {
            return;
        }

        // A worker may wait long for its first job: what it found goes now, as a job's errors go after it.
        try {
            if ($this->app->make(Errors::class)->sending()) {
                $this->app->make(Flusher::class)->flushIfPending();
            }
        } catch (Throwable) {
            // The next flush will get it.
        }
    }

    private function jobStarting(JobProcessing $event): void
    {
        $job = $event->job;

        if ($job instanceof SyncJob) {
            return;
        }

        try {
            $attempt = $job->attempts();

            // A process's first job (`queue:listen` runs each in a process of its own) and a job tried again - its
            // earlier try may be the one that died.
            if (! $this->swept || $attempt > 1) {
                $this->sweep();
            }

            $uuid = $job->uuid();
            $diedBefore = $attempt > 1 ? $this->app->make(DeadJobs::class)->diedBefore($uuid) : null;

            if ($diedBefore !== null) {
                $context = $this->breadcrumbs()->context()['job'] ?? null;

                if (is_array($context)) {
                    $this->breadcrumbs()->setContext('job', [...$context, 'died_before' => $diedBefore]);
                }
            }

            $config = $this->app['config'];
            $connection = (string) $event->connectionName;
            $retryAfter = $config->get("queue.connections.{$connection}.retry_after");
            $timeout = $job->timeout();
            $environment = (string) ($config->get('mybeast-errors.environment') ?? $this->app->environment());

            $this->reportedBefore = $this->reporter()?->lastReference();
            $this->marks->start(array_filter([
                'name' => $job->resolveName(),
                'uuid' => $uuid,
                'attempt' => $attempt,
                'max_tries' => $job->maxTries() ?? $this->tries,
                'queue' => $job->getQueue(),
                'connection' => $connection,
                'timeout' => is_numeric($timeout) && (int) $timeout > 0 ? (int) $timeout : $this->timeout,
                'retry_after' => is_numeric($retryAfter) ? (int) $retryAfter : null,
                'memory_limit_mb' => self::memoryLimit(),
                'container_memory_mb' => $this->containerLimit(),
                'worker_memory_mb' => $this->memory,
                'died_before' => $diedBefore,
                'environment' => $environment,
                'release' => Release::current($config->get('mybeast-errors.release'), $this->app->basePath()),
                // The name this server's errors carry (the contract's `server`), taken now: the sweep that reports a
                // death may run elsewhere. None on a person's own computer. The mark's `server` is the machine's own
                // name, for the sweep's rule only, and never sent.
                'server_name' => Server::name((array) $config->get('mybeast-errors', []), Contract::environment($environment)),
                'php' => PHP_VERSION,
                'laravel' => $this->app->version(),
            ], fn (mixed $value): bool => $value !== null));
        } catch (Throwable) {
            // Watching never breaks a job.
        }
    }

    private function timedOut(object $event): void
    {
        $mark = $this->marks->running();
        $timeout = $event->timeout ?? $mark['timeout'] ?? null;

        $this->marks->note(array_filter([
            'timed_out' => true,
            'timeout' => is_numeric($timeout) && (int) $timeout > 0 ? (int) $timeout : null,
        ], fn (mixed $value): bool => $value !== null), $this->steps());
    }

    /** Laravel 13: the worker was told to stop. It finishes the job first - unless whoever told it stops waiting. */
    private function interrupted(object $event): void
    {
        $signal = $event->signal ?? null;

        // By number: the names are pcntl's, and a PHP without it never gets here.
        $this->marks->note(['stopping' => match ($signal) {
            15 => 'SIGTERM',
            2 => 'SIGINT',
            3 => 'SIGQUIT',
            default => is_int($signal) ? 'signal '.$signal : 'a signal',
        }], $this->steps());
    }

    /**
     * PHP shuts down with a job still running: it exited in the middle of it, or died of a fatal error. A fatal error
     * the SDK reported is that job's report; any other end leaves the mark for the next sweep, saying how it ended.
     */
    private function processEnds(): void
    {
        try {
            if ($this->marks->running() === null) {
                $this->marks->shutdown(null);

                return;
            }

            $error = error_get_last();
            $fatal = $error !== null && in_array($error['type'], [E_COMPILE_ERROR, E_CORE_ERROR, E_ERROR, E_PARSE], true);

            $this->marks->shutdown(match (true) {
                ! $fatal => 'exit',
                $this->reporter()?->lastReference() !== $this->reportedBefore => null,
                default => 'fatal',
            }, $this->steps());
        } catch (Throwable) {
            // The process ends anyway.
        }
    }

    private function sweep(): int
    {
        $this->swept = true;

        try {
            return $this->app->make(DeadJobs::class)->sweep('worker');
        } catch (Throwable) {
            return 0;
        }
    }

    /** @return \Closure(): list<array<string, mixed>> the job's steps so far, read when a mark keeps them */
    private function steps(): \Closure
    {
        return fn (): array => $this->breadcrumbs()->all();
    }

    private function breadcrumbs(): Breadcrumbs
    {
        return $this->breadcrumbs ??= $this->app->make(Breadcrumbs::class);
    }

    private function reporter(): ?ErrorReporter
    {
        try {
            return $this->app->make(ErrorReporter::class);
        } catch (Throwable) {
            return null;
        }
    }

    /** PHP's own memory_limit, in MB: null when there is none. */
    private static function memoryLimit(): ?float
    {
        $limit = (string) ini_get('memory_limit');

        if ($limit === '' || $limit === '-1') {
            return null;
        }

        try {
            $bytes = ini_parse_quantity($limit);
        } catch (Throwable) {
            return null;
        }

        return $bytes > 0 ? JobMarks::mb($bytes) : null;
    }

    /**
     * The memory the process's container may use (cgroup v2, else v1), in MB - read once: the kernel kills a process
     * past it without a word, while PHP's own memory_limit would have been an error. Null where there is none.
     */
    private function containerLimit(): ?float
    {
        if ($this->readContainer) {
            return $this->container;
        }

        $this->readContainer = true;

        if (PHP_OS_FAMILY !== 'Linux') {
            return null;
        }

        foreach (['/sys/fs/cgroup/memory.max', '/sys/fs/cgroup/memory/memory.limit_in_bytes'] as $file) {
            $value = is_readable($file) ? trim((string) @file_get_contents($file)) : '';

            if (ctype_digit($value) && (int) $value > 0 && (int) $value < 2 ** 60) {
                return $this->container = JobMarks::mb((int) $value);
            }
        }

        return null;
    }
}
