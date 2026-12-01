<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use MyBeast\Errors\Laravel\Capture\Breadcrumbs;
use MyBeast\Errors\Laravel\Capture\ErrorReporter;
use MyBeast\Errors\Laravel\Capture\EventSink;
use MyBeast\Errors\Laravel\Capture\IdentityResolver;
use MyBeast\Errors\Laravel\Capture\Outbox;
use MyBeast\Errors\Laravel\Capture\Scrubber;
use MyBeast\Errors\Laravel\Capture\Spool;
use MyBeast\Errors\Laravel\Capture\SpoolSink;
use MyBeast\Errors\Laravel\Console\FlushCommand;
use MyBeast\Errors\Laravel\Console\ReleaseCommand;
use MyBeast\Errors\Laravel\Console\TestCommand;
use MyBeast\Errors\Laravel\Http\MeasureRequests;
use MyBeast\Errors\Laravel\Http\ReceiveController;
use MyBeast\Errors\Laravel\Http\TokenController;
use MyBeast\Errors\Laravel\Http\WebhookController;
use MyBeast\Errors\Laravel\Performance\Recorder;
use MyBeast\Errors\Laravel\Receive\Inbox;
use MyBeast\Errors\Laravel\Receive\Receiving;
use MyBeast\Errors\Laravel\Sending\Record;
use MyBeast\Errors\Laravel\Sending\Sends;
use MyBeast\Errors\Laravel\Transport\Flusher;
use MyBeast\Errors\Laravel\Transport\ReceivedFlusher;
use MyBeast\Errors\Laravel\Transport\ServiceClient;
use MyBeast\Errors\Laravel\Transport\TransactionFlusher;
use Throwable;

/**
 * Plugs My Beast errors in without the host writing code: every reported exception is captured (the exception handler's
 * reportable callbacks - Laravel's dontReport list still applies), breadcrumbs are collected, the spool is sent
 * after each response and job and every minute, and the webhook route answers when a webhook secret is set. With
 * performance on (MYBEAST_ERRORS_PERFORMANCE=true), requests and jobs are measured too. With receiving on
 * (MYBEAST_ERRORS_RECEIVE=true), the pages send their errors to a route of this app, and this server passes them on.
 */
final class ErrorsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/mybeast-errors.php', 'mybeast-errors');

        // The host's scrub rules live in a static list (Scrubber runs everywhere, even where the container is gone):
        // each app starts it empty, so a test suite booting thousands of apps does not pile them up.
        Scrubber::forget();

        $config = fn (): array => (array) $this->app['config']->get('mybeast-errors', []);

        $this->app->singleton(Errors::class, fn ($app): Errors => new Errors($app, $config()));
        $this->app->singleton(Breadcrumbs::class, fn (): Breadcrumbs => new Breadcrumbs((int) ($config()['breadcrumbs'] ?? 30)));
        $this->app->singleton(IdentityResolver::class);
        $this->app->singleton(Spool::class, fn (): Spool => new Spool((string) $config()['spool_path']));
        $this->app->singleton(SpoolSink::class);
        $this->app->singleton(Record::class, fn (): Record => new Record(is_string($config()['record_channel'] ?? null) ? $config()['record_channel'] : null));
        $this->app->singleton(Receiving::class, fn (): Receiving => new Receiving($config()));
        // A captured event: the record at home first, then the spool as far as MYBEAST_ERRORS_SENDS lets it leave.
        $this->app->singleton(EventSink::class, fn ($app): EventSink => new Outbox(
            $app->make(SpoolSink::class),
            $app->make(Record::class),
            $app->make(Errors::class)->sends() ?? Sends::NOTHING,
        ));
        $this->app->singleton(ErrorReporter::class, fn ($app): ErrorReporter => new ErrorReporter(
            $app,
            $config(),
            $app->make(Breadcrumbs::class),
            $app->make(EventSink::class),
            $app->make(IdentityResolver::class),
        ));
        $this->app->singleton(Flusher::class, fn ($app): Flusher => new Flusher(
            $app->make(Spool::class),
            $app->make(SpoolSink::class),
            $app->make(Errors::class)->sending()
                ? new ServiceClient(rtrim((string) $config()['url'], '/'), (string) $config()['secret'])
                : null,
        ));

        // The pages' errors this app received wait in a spool of their own: they go to another door of the service.
        $receivedSpool = fn (): Spool => new Spool((string) ($config()['receive']['spool_path'] ?? storage_path('app/private/mybeast-errors-received')));
        $this->app->singleton(Inbox::class, fn ($app): Inbox => new Inbox(
            $receivedSpool(),
            $app->make(Record::class),
            $app->make(Errors::class)->sends() ?? Sends::NOTHING,
        ));
        $this->app->singleton(ReceivedFlusher::class, fn ($app): ReceivedFlusher => new ReceivedFlusher(
            $receivedSpool(),
            $app->make(Inbox::class),
            $app->make(Errors::class)->sending()
                ? new ServiceClient(rtrim((string) $config()['url'], '/'), (string) $config()['secret'])
                : null,
            $app->make(Spool::class),
        ));

        // Performance samples wait in a spool of their own: errors never queue behind them.
        $performanceSpool = fn (): Spool => new Spool((string) ($config()['performance']['spool_path'] ?? storage_path('app/private/mybeast-errors-performance')));
        $this->app->singleton(Recorder::class, fn ($app): Recorder => new Recorder($performanceSpool(), $config(), $app->basePath()));
        $this->app->singleton(TransactionFlusher::class, fn ($app): TransactionFlusher => new TransactionFlusher(
            $performanceSpool(),
            $app->make(Errors::class)->measuring()
                ? new ServiceClient(rtrim((string) $config()['url'], '/'), (string) $config()['secret'])
                : null,
        ));
    }

    public function boot(): void
    {
        $this->publishes([__DIR__.'/../config/mybeast-errors.php' => config_path('mybeast-errors.php')], 'mybeast-errors-config');

        if ($this->app->runningInConsole()) {
            $this->commands([FlushCommand::class, ReleaseCommand::class, TestCommand::class]);
        }

        $this->bootWebhookRoute();
        $this->bootTokenRoute();
        $this->bootReceiveRoute();

        $handler = $this->app->make(ExceptionHandler::class);

        // Always hooked - capture() asks whether it is on at the time, so Errors::fake() in a test sees reports even
        // where the SDK is not configured. Returns nothing: the host's own logging still runs. Not an instanceof
        // check: in artisan, Collision wraps the handler and forwards reportable() to it.
        if (method_exists($handler, 'reportable')) {
            $handler->reportable(function (Throwable $e): void {
                $this->app->make(Errors::class)->capture($e);
            });
        }

        if (! $this->app->make(Errors::class)->capturing()) {
            return;
        }

        $this->bootBreadcrumbs();

        // With MYBEAST_ERRORS_SENDS=nothing the reports are in the record at home and nothing waits to be sent.
        if (! $this->app->make(Errors::class)->sending()) {
            return;
        }

        // Sent right after the response went out (PHP-FPM has already answered), and after each queued job.
        $this->app->terminating(fn () => $this->flushQuietly());
        Event::listen([JobProcessed::class, JobFailed::class], fn () => $this->flushQuietly());

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('mybeast:errors-flush')->everyMinute()->withoutOverlapping();
        });

        if ($this->app->make(Errors::class)->measuring()) {
            $this->bootPerformance();
        }
    }

    private function flushQuietly(): void
    {
        try {
            $this->app->make(Flusher::class)->flushIfPending();
            $this->app->make(ReceivedFlusher::class)->flushIfPending();
        } catch (Throwable) {
            // The minutely flush will get it.
        }
    }

    /**
     * How long requests and jobs take: the first global middleware measures a request, the queue's events a job, and
     * every query and outgoing call counts in whatever is being measured. Off (no listener at all) unless the host
     * turned it on.
     */
    private function bootPerformance(): void
    {
        try {
            $kernel = $this->app->make(HttpKernel::class);

            if (method_exists($kernel, 'prependMiddleware')) {
                $kernel->prependMiddleware(MeasureRequests::class);
            }
        } catch (Throwable) {
            // No HTTP kernel (a bare console app): jobs are still measured.
        }

        // Resolved on first use, then kept: the query listener runs on every query.
        $recorder = null;
        $measure = function () use (&$recorder): Recorder {
            return $recorder ??= $this->app->make(Recorder::class);
        };

        Event::listen(QueryExecuted::class, fn (QueryExecuted $query) => $measure()->query($query->sql, (float) $query->time));

        Event::listen(JobProcessing::class, fn (JobProcessing $event) => $measure()->start('job', $event->job->resolveName()));
        Event::listen(JobProcessed::class, fn () => $this->finishJob($measure(), failed: false));
        Event::listen(JobExceptionOccurred::class, fn () => $this->finishJob($measure(), failed: true));

        // Outgoing calls, by host - timed from sending to the answer (or the failure). The SDK's own calls to the
        // service are not the host's.
        $own = (string) parse_url((string) config('mybeast-errors.url'), PHP_URL_HOST);
        $sending = [];
        $host = fn (string $url): ?string => ($name = parse_url($url, PHP_URL_HOST)) && $name !== $own ? (string) $name : null;
        $key = fn (object $event): string => $event->request->method().' '.$event->request->url();

        Event::listen(RequestSending::class, function (RequestSending $event) use (&$sending, $measure, $host, $key): void {
            if ($measure()->measuring() && $host($event->request->url()) !== null) {
                // Calls that never got an answer must not pile up in a long-lived worker.
                $sending = count($sending) > 100 ? [] : $sending;
                $sending[$key($event)][] = microtime(true);
            }
        });
        $answered = function (ResponseReceived|ConnectionFailed $event) use (&$sending, $measure, $host, $key): void {
            $name = $host($event->request->url());
            $waiting = $key($event);

            if ($name === null || ($sending[$waiting] ?? []) === []) {
                return;
            }

            $started = array_shift($sending[$waiting]);

            if ($sending[$waiting] === []) {
                unset($sending[$waiting]);
            }

            $measure()->http($name, (microtime(true) - $started) * 1000);
        };
        Event::listen(ResponseReceived::class, $answered);
        Event::listen(ConnectionFailed::class, $answered);
    }

    /** A job ended. Outside a request it goes to the spool right away; inside one (the sync queue) with the request. */
    private function finishJob(Recorder $recorder, bool $failed): void
    {
        try {
            $recorder->finish('job', null, failed: $failed);

            if (! $recorder->measuring()) {
                $recorder->store();
            }
        } catch (Throwable) {
            // Measuring never breaks a job.
        }
    }

    private function bootWebhookRoute(): void
    {
        if (! is_string(config('mybeast-errors.webhook_secret')) || config('mybeast-errors.webhook_secret') === '') {
            return;
        }

        // Outside the web group: no session, no CSRF - the signature is the check.
        Route::post((string) config('mybeast-errors.webhook_path', 'mybeast/errors/webhook'), WebhookController::class)->name('mybeast.errors.webhook');
    }

    /** A page's token renewed before it runs out (Http\TokenController): only where tokens are signed at all. */
    private function bootTokenRoute(): void
    {
        if (! is_string(config('mybeast-errors.signing_key')) || config('mybeast-errors.signing_key') === '' || config('mybeast-errors.token_path') === false) {
            return;
        }

        Route::middleware('web')->get((string) config('mybeast-errors.token_path', 'mybeast/errors/token'), TokenController::class)->name('mybeast.errors.token');
    }

    /**
     * The pages' errors, received here (Http\ReceiveController): only when it was asked for and everything it needs
     * is said. Asked for and not on, the reason goes to the log - once an hour, not with every request - and the pages
     * get no config at all (Errors::clientConfig): they must not fall back to the service.
     */
    private function bootReceiveRoute(): void
    {
        $receiving = $this->app->make(Receiving::class);

        if (! $receiving->wanted()) {
            return;
        }

        if (! $receiving->on()) {
            $this->sayOnceAnHour('receive-off', 'My Beast errors: receiving is asked for (MYBEAST_ERRORS_RECEIVE) and is off, so the pages send nothing. '.$receiving->why());

            return;
        }

        RateLimiter::for('mybeast-errors-receive', fn (Request $request): array => [
            Limit::perMinute($receiving->perMinute('address'))->by('mybeast-errors-receive:'.$request->ip()),
            Limit::perMinute($receiving->perMinute('key'))->by('mybeast-errors-receive'),
        ]);

        // Outside the web group: no session, no CSRF - a page of another origin posts here, as it would to the service.
        Route::match(['post', 'options'], $receiving->path().'/v1/browser-errors', ReceiveController::class)
            ->middleware('throttle:mybeast-errors-receive')
            ->name('mybeast.errors.receive');
    }

    /** A line for the log that every request would repeat: at most once an hour, by a marker beside the spool. */
    private function sayOnceAnHour(string $name, string $message): void
    {
        $marker = rtrim((string) config('mybeast-errors.spool_path'), '/').'/.said-'.$name;

        if (is_file($marker) && filemtime($marker) > time() - 3600) {
            return;
        }

        @mkdir(dirname($marker), 0750, true);
        @touch($marker);

        try {
            Log::warning($message);
        } catch (Throwable) {
            // A log that cannot be written must not stop the app from starting.
        }
    }

    /** What happened just before an error - the last queries, log lines and steps. */
    private function bootBreadcrumbs(): void
    {
        // Resolved on first use, then kept: the query listener runs on every query.
        $breadcrumbs = null;
        $crumbs = function () use (&$breadcrumbs): Breadcrumbs {
            return $breadcrumbs ??= $this->app->make(Breadcrumbs::class);
        };

        Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($crumbs): void {
            // SQL with placeholders only - the bindings are customers' data, and so is a literal written into raw SQL.
            $crumbs()->add('query', Scrubber::sql($query->sql), ['ms' => round($query->time, 1)], scrub: false);
        });

        // Octane keeps the app between requests: each request, task and tick starts with a clean trail and no
        // reference of the one before, or one person's queries would show in another's error.
        Event::listen(['Laravel\Octane\Events\RequestReceived', 'Laravel\Octane\Events\TaskReceived', 'Laravel\Octane\Events\TickReceived'], function () use ($crumbs): void {
            $crumbs()->reset();
            $this->app->make(ErrorReporter::class)->forget();
        });

        Event::listen(MessageLogged::class, function (MessageLogged $log) use ($crumbs): void {
            // The SDK's own lines are not the host's trail: its warnings, and a report written into the record.
            if (! str_starts_with($log->message, 'My Beast errors:') && $log->message !== Record::LINE) {
                $crumbs()->add('log', $log->message, ['level' => $log->level]);
            }
        });

        Event::listen(RouteMatched::class, function (RouteMatched $event) use ($crumbs): void {
            $crumbs()->setTransaction($event->route->getName() ?? $event->route->uri());
            $crumbs()->add('http', $event->request->method().' /'.ltrim($event->route->uri(), '/'));
        });

        Event::listen(JobProcessing::class, function (JobProcessing $event) use ($crumbs): void {
            // Workers live long: each job starts with a clean trail.
            $crumbs()->reset();
            $crumbs()->setTransaction('job '.$event->job->resolveName());
            $crumbs()->setContext('job', [
                'name' => $event->job->resolveName(),
                'queue' => $event->job->getQueue(),
                'connection' => $event->connectionName,
                'attempt' => $event->job->attempts(),
                'max_tries' => $event->job->maxTries(),
            ]);
            $crumbs()->add('queue', 'Started '.$event->job->resolveName());
        });

        Event::listen(CommandStarting::class, function (CommandStarting $event) use ($crumbs): void {
            if ($event->command !== null && $crumbs()->transaction() === null) {
                $crumbs()->setTransaction('artisan '.$event->command);
            }
        });
    }
}
