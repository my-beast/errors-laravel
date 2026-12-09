<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Jobs;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Event;
use MyBeast\Errors\Laravel\Capture\Breadcrumbs;
use MyBeast\Errors\Laravel\Capture\Release;
use MyBeast\Errors\Laravel\Capture\Spool;
use MyBeast\Errors\Laravel\Errors;
use MyBeast\Errors\Laravel\Transport\JobFlusher;
use MyBeast\Errors\Laravel\Transport\ServiceClient;
use Throwable;

/**
 * Flaky or broken: whether a queued job that failed a try worked on a later one.
 *
 * A try that fails says so on its own event: `context.job` carries the job's uuid and try (the provider's
 * JobProcessing listener), and from here how the try ended - `ended` is `retried` when the job goes back on the
 * queue (with `retry_in`, the seconds until its next try, where the worker says so) and `failed` when it is not
 * tried again (it used its tries, or deleted itself). Only "it worked on a later try" is news that failing try
 * cannot carry: a job that ends well on try 2 or later leaves a note - its uuid, its class, the try, the
 * environment and the release - in a spool of its own, and the SDK's flush sends the notes to POST /v1/jobs
 * (Transport\JobFlusher). The service puts the two together: of the jobs that failed a try with an issue, how many
 * recovered, and on which try.
 *
 * Not on the sync queue: it runs a job once, inside what queued it, and never tries it again. A job's tries count
 * its releases too (a rate limit, an overlap): one released and then done on try 2 leaves a note as well, which the
 * service keeps a day for an event of the same uuid and then drops.
 */
final class Retries
{
    /** What a uuid may be: Laravel's own are UUIDs, a payload pushed by hand may carry anything. */
    private const UUID = '/^[A-Za-z0-9._:-]{8,64}$/';

    public function __construct(
        private readonly Spool $spool,
        private readonly Breadcrumbs $breadcrumbs,
        private readonly Errors $errors,
        private readonly ?string $release,
    ) {}

    /** The notes' spool and their sender (the provider's register()). */
    public static function bind(Application $app): void
    {
        $config = fn (): array => (array) $app['config']->get('mybeast-errors', []);
        $spool = fn (): Spool => new Spool((string) ($config()['jobs']['spool_path'] ?? storage_path('app/private/mybeast-errors-jobs')));

        $app->singleton(self::class, fn ($app): self => new self(
            $spool(),
            $app->make(Breadcrumbs::class),
            $app->make(Errors::class),
            Release::current($config()['release'] ?? null, $app->basePath()),
        ));
        $app->singleton(JobFlusher::class, fn ($app): JobFlusher => new JobFlusher(
            $spool(),
            $app->make(Errors::class)->sending() && ($config()['jobs']['enabled'] ?? true) === true
                ? new ServiceClient(rtrim((string) $config()['url'], '/'), (string) $config()['secret'])
                : null,
        ));
    }

    /** The queue's events (the provider's boot(), where the SDK sends). */
    public static function listen(Application $app): void
    {
        if (($app['config']->get('mybeast-errors.jobs.enabled') ?? true) !== true) {
            return;
        }

        $retries = fn (): self => $app->make(self::class);

        Event::listen(JobExceptionOccurred::class, fn (JobExceptionOccurred $event) => $retries()->failed($event));
        // By name: Laravel 12's first releases did not have it, and say nothing of the next try's time.
        Event::listen('Illuminate\Queue\Events\JobReleasedAfterException', fn (object $event) => $retries()->released($event));
        Event::listen(JobProcessed::class, fn (JobProcessed $event) => $retries()->worked($event));
    }

    /**
     * The try failed, and the worker has decided what comes next: it marked a job that used its tries as failed, and
     * one that is neither failed nor deleted goes back on the queue. The exception is reported after this.
     */
    public function failed(JobExceptionOccurred $event): void
    {
        try {
            if ($event->job instanceof SyncJob) {
                return;
            }

            $this->mark(['ended' => $event->job->hasFailed() || $event->job->isDeleted() ? 'failed' : 'retried']);
        } catch (Throwable) {
            // Marking never breaks the worker.
        }
    }

    /** It went back on the queue: in how many seconds its next try is due, where the worker says so. */
    public function released(object $event): void
    {
        try {
            $backoff = property_exists($event, 'backoff') ? $event->backoff : null;

            if (is_numeric($backoff)) {
                $this->mark(['ended' => 'retried', 'retry_in' => max(0, (int) $backoff)]);
            }
        } catch (Throwable) {
            // As above.
        }
    }

    /**
     * It ran to its end. Laravel says so for a job that released itself, and for one it failed by hand, too: only
     * one neither released nor failed worked. On try 1 that is no news.
     */
    public function worked(JobProcessed $event): void
    {
        try {
            $job = $event->job;

            // A test's fake sends nothing, and leaves nothing behind for a later flush to send either.
            if ($job instanceof SyncJob || $job->hasFailed() || $job->isReleased() || $job->attempts() < 2 || ! $this->errors->sending()) {
                return;
            }

            $uuid = $job->uuid();

            if (! is_string($uuid) || preg_match(self::UUID, $uuid) !== 1) {
                return;
            }

            $this->spool->write(array_filter([
                'uuid' => $uuid,
                'job' => mb_substr($job->resolveName(), 0, 255),
                'try' => $job->attempts(),
                'at' => gmdate('Y-m-d\TH:i:s').sprintf('.%03dZ', (int) (microtime(true) * 1000) % 1000),
                'environment' => $this->errors->environment(),
                'release' => $this->release,
            ], fn (mixed $value): bool => $value !== null));
        } catch (Throwable) {
            // A note lost is a job the service does not know recovered: never a broken worker.
        }
    }

    /** @param  array<string, mixed>  $facts */
    private function mark(array $facts): void
    {
        $job = $this->breadcrumbs->context()['job'] ?? null;

        // Only a job the provider started a trail for: a sync job's facts are its request's.
        if (is_array($job)) {
            $this->breadcrumbs->setContext('job', array_merge($job, $facts));
        }
    }
}
