<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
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
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use MyBeast\Errors\Laravel\Capture\Breadcrumbs;
use MyBeast\Errors\Laravel\Capture\ErrorReporter;
use MyBeast\Errors\Laravel\Capture\EventSink;
use MyBeast\Errors\Laravel\Capture\Headroom;
use MyBeast\Errors\Laravel\Capture\IdentityResolver;
use MyBeast\Errors\Laravel\Capture\Livewire;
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
use MyBeast\Errors\Laravel\Tasks\TaskRecorder;
use MyBeast\Errors\Laravel\Transport\CatchUp;
use MyBeast\Errors\Laravel\Transport\Flusher;
use MyBeast\Errors\Laravel\Transport\ReceivedFlusher;
use MyBeast\Errors\Laravel\Transport\ServiceClient;
use MyBeast\Errors\Laravel\Transport\TaskFlusher;
use MyBeast\Errors\Laravel\Transport\TransactionFlusher;
use Throwable;
use WeakReference;

/**
 * Plugs My Beast errors in without the host writing code: every reported exception is captured (the exception handler's
 * reportable callbacks - Laravel's dontReport list still applies), breadcrumbs are collected, the spool is sent
 * after each response and job, when a process dies of a fatal error, and every minute - by the scheduler, or where
 * none runs by the end of a later request (Transport\CatchUp) -, and the webhook route answers when a webhook secret
 * is set. With performance on (MYBEAST_ERRORS_PERFORMANCE=true), requests and jobs are measured too. With receiving
 * on (MYBEAST_ERRORS_RECEIVE=true), the pages send their errors to a route of this app, and this server passes them
 * on.
 */
final class ErrorsServiceProvider extends ServiceProvider
{
    /** The app a dying process sends for (one shutdown function a process, however many apps a test suite boots). */
    private static ?WeakReference $current = null;

    private static bool $watchingShutdown = false;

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

        $this->app->singleton(CatchUp::class, fn ($app): CatchUp => new CatchUp(
            $app->make(Errors::class),
            $app->make(Spool::class),
            $app->make(Flusher::class),
            $app->make(TransactionFlusher::class),
            $app->make(ReceivedFlusher::class),
            (int) ($config()['catch_up_seconds'] ?? 15),
            $app->make(Transport\JobFlusher::class),
            $app->make(Transport\CountFlusher::class),
        ));

        // What the scheduler ran waits in a spool of its own too (Tasks\TaskRecorder).
        $taskSpool = fn (): Spool => new Spool((string) ($config()['tasks']['spool_path'] ?? storage_path('app/private/mybeast-errors-tasks')));
        $watching = fn ($app): bool => $app->make(Errors::class)->sending() && (($config()['tasks']['enabled'] ?? true) === true);
        $zone = fn (): ?string => ($name = $this->app['config']->get('app.schedule_timezone') ?? $this->app['config']->get('app.timezone')) && is_string($name) ? $name : null;
        $this->app->singleton(TaskRecorder::class, fn ($app): TaskRecorder => new TaskRecorder($taskSpool(), $app->basePath(), $zone()));
        $this->app->singleton(TaskFlusher::class, fn ($app): TaskFlusher => new TaskFlusher(
            $taskSpool(),
            $watching($app) ? new ServiceClient(rtrim((string) $config()['url'], '/'), (string) $config()['secret']) : null,
            $app->make(Errors::class)->environment(),
            Capture\Release::current($config()['release'] ?? null, $app->basePath()),
            $app->basePath(),
            $zone(),
            (string) $app->environment(),
            Capture\Server::name($config(), $app->make(Errors::class)->environment()),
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

        // Notes of jobs that worked on a later try wait in a spool of their own (Jobs\Retries).
        Jobs\Retries::bind($this->app);

        // Exact counts of requests and jobs wait in a spool of their own (Counts\Counting).
        Counts\Counting::register($this->app, $config);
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
                Headroom::for($e);
                $this->app->make(Errors::class)->capture($e);
            });
        }

        if (! $this->app->make(Errors::class)->capturing()) {
            Headroom::arm(0);

            return;
        }

        // A request that runs out of memory gets room to be reported in (Capture\Headroom).
        Headroom::arm(max(0, (int) config('mybeast-errors.out_of_memory_room_mb', 16)) * 1048576);

        $this->bootBreadcrumbs();
        Queue\WatchJobs::listen($this->app);

        // With MYBEAST_ERRORS_SENDS=nothing the reports are in the record at home and nothing waits to be sent.
        if (! $this->app->make(Errors::class)->sending()) {
            return;
        }

        // Sent right after the response went out (PHP-FPM has already answered), and after each queued job - and
        // with it, where no scheduler runs the minutely flush, what that would have sent.
        $this->app->terminating(fn () => $this->afterWork($this->ranARequest() ? 'request' : 'command'));
        Event::listen([JobProcessed::class, JobFailed::class], fn () => $this->afterWork('job'));
        // A failed job's own error, reported once the job has ended: before the worker goes for the next job.
        Queue\SendBeforeNextJob::listen($this->app);
        $this->sendWhenTheProcessDies();

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('mybeast:errors-flush --scheduled')->everyMinute()->withoutOverlapping();
        });

        if ($this->app->make(Errors::class)->measuring()) {
            $this->bootPerformance();
        }

        if ((config('mybeast-errors.tasks.enabled') ?? true) === true) {
            $this->bootTasks();
        }

        Jobs\Retries::listen($this->app);

        Counts\Counting::listen($this->app);
    }

    /**
     * The scheduler's tasks, watched by themselves: each run is noted as the scheduler says it (Tasks\TaskRecorder),
     * and the minutely flush sends the runs and the schedule. Nothing is added to the host's schedule lines.
     */
    private function bootTasks(): void
    {
        $recorder = fn (): TaskRecorder => $this->app->make(TaskRecorder::class);

        Event::listen(ScheduledTaskStarting::class, fn (ScheduledTaskStarting $event) => $recorder()->starting($event));
        Event::listen(ScheduledTaskFinished::class, fn (ScheduledTaskFinished $event) => $recorder()->finished($event));
        Event::listen(ScheduledTaskFailed::class, fn (ScheduledTaskFailed $event) => $recorder()->failed($event));
        Event::listen(ScheduledTaskSkipped::class, fn (ScheduledTaskSkipped $event) => $recorder()->skipped($event));
        Event::listen(ScheduledBackgroundTaskFinished::class, fn (ScheduledBackgroundTaskFinished $event) => $recorder()->backgroundFinished($event));
    }

    /** A route matched, or this is no console at all (runningInConsole() alone is true for a test's requests too). */
    private function ranARequest(): bool
    {
        try {
            return ! $this->app->runningInConsole() || ($this->app->bound('request') && $this->app->make('request')->route() !== null);
        } catch (Throwable) {
            return false;
        }
    }

    /** @param  'request'|'job'|'command'  $by */
    private function afterWork(string $by): void
    {
        try {
            $catchUp = $this->app->make(CatchUp::class);
            $went = $this->app->make(Flusher::class)->flushIfPending();
            // The pages' errors this process received wait in a spool of their own, and are held back the same way.
            $this->app->make(ReceivedFlusher::class)->flushIfPending();

            if (! $went) {
                // The service did not take this process's own: asking it again now would only hold the worker.
                $catchUp->wait();
            } elseif ($catchUp->due()) {
                $catchUp->run($by);
            }
        } catch (Throwable) {
            // The next flush will get it.
        }
    }

    /**
     * A request that dies of a fatal error (out of memory, out of time) never reaches its terminating step: Laravel
     * reports the error from PHP's shutdown and the process ends. What it captured then would wait in the spool,
     * so this process sends it as its last act - after Laravel's own shutdown step, which was registered first and
     * has answered the browser by then.
     */
    private function sendWhenTheProcessDies(): void
    {
        self::$current = WeakReference::create($this->app);

        if (self::$watchingShutdown) {
            return;
        }

        self::$watchingShutdown = true;

        register_shutdown_function(static function (): void {
            try {
                self::$current?->get()?->make(Flusher::class)->flushIfPending();
            } catch (Throwable) {
                // A later flush will get it.
            }
        });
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

    /**
     * What the app sent out before an error: calls to other services (the host and a scrubbed path, the status, how
     * long - never a body, a header or a query's values), e-mails and notifications by their class (never a subject
     * or a recipient), jobs it queued. Often the cause stands right there: "POST api.example.com/emails → 429".
     * By their names, so the SDK needs none of those packages itself.
     *
     * @param  \Closure(): Breadcrumbs  $crumbs
     */
    private function bootOutgoingBreadcrumbs(\Closure $crumbs): void
    {
        $own = (string) parse_url((string) config('mybeast-errors.url'), PHP_URL_HOST);
        $call = function (object $event, ?int $status, ?float $seconds) use ($crumbs, $own): void {
            try {
                $url = (string) $event->request->url();
                $host = (string) parse_url($url, PHP_URL_HOST);

                if ($host === '' || $host === $own) {
                    return;
                }

                $crumbs()->add('call', $event->request->method().' '.$host.Scrubber::url($url), array_filter(['status' => $status ?? 0, 'ms' => $seconds === null ? null : round($seconds * 1000, 1)], fn (mixed $value): bool => $value !== null));
            } catch (Throwable) {
                // A step that cannot be read is left out.
            }
        };

        Event::listen(ResponseReceived::class, fn (ResponseReceived $event) => $call($event, $event->response->status(), $event->response->transferStats?->getTransferTime()));
        Event::listen(ConnectionFailed::class, fn (ConnectionFailed $event) => $call($event, null, null));

        Event::listen('Illuminate\Mail\Events\MessageSent', function (object $event) use ($crumbs): void {
            $class = $event->data['__laravel_mailable'] ?? $event->data['__laravel_notification'] ?? null;
            $crumbs()->add('mail', is_string($class) ? 'Sent '.class_basename($class) : 'Sent an e-mail', scrub: false);
        });

        Event::listen(['Illuminate\Notifications\Events\NotificationSent', 'Illuminate\Notifications\Events\NotificationFailed'], function (object $event) use ($crumbs): void {
            $failed = str_ends_with($event::class, 'NotificationFailed');
            $crumbs()->add('notification', ($failed ? 'Could not send ' : 'Sent ').class_basename($event->notification).' by '.(is_string($event->channel) ? class_basename($event->channel) : 'a channel'), scrub: false);
        });

        Event::listen('Illuminate\Queue\Events\JobQueued', function (object $event) use ($crumbs): void {
            try {
                $name = is_object($event->job) ? $event->job::class : (is_string($event->job) ? $event->job : 'a job');
                $crumbs()->add('queue', 'Queued '.$name, scrub: false);
            } catch (Throwable) {
                // Left out.
            }
        });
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
            // Every Livewire page shares one route: what ran is the component and its method (Capture\Livewire).
            $livewire = Livewire::called($event->request);

            if ($livewire !== null) {
                $crumbs()->setTransaction(Livewire::name($event->request));
                $crumbs()->setContext('livewire', $livewire);
                $crumbs()->add('livewire', $livewire['component'].($livewire['method'] !== null ? '::'.$livewire['method'] : '').($livewire['more'] > 0 ? ' and '.$livewire['more'].' more' : ''));

                return;
            }

            $crumbs()->setTransaction($event->route->getName() ?? $event->route->uri());
            $crumbs()->add('http', $event->request->method().' /'.ltrim($event->route->uri(), '/'));
        });

        $this->bootOutgoingBreadcrumbs($crumbs);

        Event::listen(JobProcessing::class, function (JobProcessing $event) use ($crumbs): void {
            // On the sync queue a job runs inside what queued it: it is one of that request's steps, and wiping the
            // trail here took the request's own steps - and its tags - away for the rest of it.
            if ($event->job instanceof SyncJob) {
                $crumbs()->add('queue', 'Ran '.$event->job->resolveName().' in place', scrub: false);

                return;
            }

            // Workers live long: each job starts with a clean trail.
            $crumbs()->reset();
            $crumbs()->setTransaction('job '.$event->job->resolveName());
            $crumbs()->setContext('job', [
                'name' => $event->job->resolveName(),
                'queue' => $event->job->getQueue(),
                'connection' => $event->connectionName,
                'attempt' => $event->job->attempts(),
                'max_tries' => $event->job->maxTries(),
                'uuid' => $event->job->uuid(),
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
