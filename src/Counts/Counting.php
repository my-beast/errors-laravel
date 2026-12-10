<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Counts;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Event;
use MyBeast\Errors\Laravel\Capture\Release;
use MyBeast\Errors\Laravel\Capture\Spool;
use MyBeast\Errors\Laravel\Errors;
use MyBeast\Errors\Laravel\Transport\CountFlusher;
use MyBeast\Errors\Laravel\Transport\ServiceClient;

/**
 * Exact counts of what this app served and ran (config `counts`): every request by its route's pattern and status,
 * every queued job's attempt by its class. On while errors are sent; MYBEAST_ERRORS_COUNTS=false switches it off.
 * The service tells from them whether a fix held ("Confirmed fixed") and when a route's 4xx jumped after a release.
 */
final class Counting
{
    /**
     * The counter and its flusher (the provider's register()).
     *
     * @param  Closure(): array<string, mixed>  $config
     */
    public static function register(Application $app, Closure $config): void
    {
        $directory = fn (): string => (string) ($config()['counts']['spool_path'] ?? storage_path('app/private/mybeast-errors-counts'));

        $app->singleton(Counter::class, fn ($app): Counter => new Counter($directory(), Release::current($config()['release'] ?? null, $app->basePath())));
        $app->singleton(CountFlusher::class, fn ($app): CountFlusher => new CountFlusher(
            $directory(),
            new Spool($directory().'/batches'),
            self::on($app) ? new ServiceClient(rtrim((string) $config()['url'], '/'), (string) $config()['secret']) : null,
            $app->make(Errors::class)->environment(),
        ));
    }

    /** Counting: errors are sent, and counts are not switched off. */
    public static function on(Application $app): bool
    {
        return $app->make(Errors::class)->sending() && ($app['config']->get('mybeast-errors.counts.enabled') ?? true) === true;
    }

    /**
     * Every request the kernel answered - a route's, or none's: a 404 with no route is counted too, in one bucket -
     * and every attempt of a queued job (the provider's boot()). Written after the response, never before it.
     */
    public static function listen(Application $app): void
    {
        if (! self::on($app)) {
            return;
        }

        // Resolved on first use, then kept: this runs on every request and job.
        $counter = null;
        $count = function () use ($app, &$counter): Counter {
            return $counter ??= $app->make(Counter::class);
        };

        Event::listen(RequestHandled::class, fn (RequestHandled $event) => $count()->request($event->request, $event->response));
        Event::listen(JobProcessed::class, fn (JobProcessed $event) => $count()->job($event->job, $event->job->hasFailed()));
        Event::listen(JobExceptionOccurred::class, fn (JobExceptionOccurred $event) => $count()->job($event->job, true));
        $app->terminating(fn () => $count()->write());
    }

    /** @return int how many minutes went out */
    public static function flush(Application $app, int $timeout = 15, int $maxBatches = 10): int
    {
        return self::on($app) ? $app->make(CountFlusher::class)->flush($timeout, $maxBatches) : 0;
    }
}
