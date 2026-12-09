<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Capture;

use ArrayObject;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Throwable;
use WeakMap;

/**
 * The capture side: every REPORTED exception - a
 * request, a queued job, a scheduled task, artisan - becomes an event (schemas/v1/error-event.schema.json) in the
 * sink. Laravel's dontReport list never reaches it.
 *
 * The one rule: reporting must never make things worse. Nothing here throws, a failure while reporting is logged
 * and dropped, a report cannot trigger another report, and nothing touches the database or the network here - the
 * spool is a file, and Transport\Flusher sends it after the response.
 */
final class ErrorReporter
{
    /** Where mybeast/logs-laravel keeps the id its lines carry, for the jobs a run queues (its Scope::CONTEXT_KEY). */
    private const LOGS_REQUEST_ID = 'mybeast_logs_request_id';

    private const REQUEST_ID = '/^[A-Za-z0-9._:-]{1,64}$/';

    /** The names of the SDK's own tags (ownTags()): every other tag of an event is the host's own. */
    public const OWN_TAGS = ['environment', 'release', 'transaction', 'runtime', 'handled_by', 'route', 'action', 'queue', 'livewire'];

    /** @var WeakMap<Throwable, true> */
    private WeakMap $seen;

    /** The last reference handed out in this request, e.g. "7F3A9C21". */
    private ArrayObject $state;

    private bool $capturing = false;

    /** @param  array<string, mixed>  $config  config('mybeast-errors') */
    public function __construct(
        private readonly Application $app,
        private readonly array $config,
        private readonly Breadcrumbs $breadcrumbs,
        private readonly EventSink $sink,
        private readonly IdentityResolver $identity,
    ) {
        $this->seen = new WeakMap;
        $this->state = new ArrayObject;
    }

    public static function referenceFor(string $eventId): string
    {
        return strtoupper(substr(str_replace('-', '', $eventId), -8));
    }

    /** What the customer can quote ("mention reference 7F3A9C21") - set before anything is sent. */
    public function lastReference(): ?string
    {
        return $this->state['reference'] ?? null;
    }

    /** A new request begins in a process that outlives it (Octane): the last one's reference is not this one's. */
    public function forget(): void
    {
        unset($this->state['reference']);
    }

    /**
     * @param  'warning'|'error'|'fatal'|null  $level  the host's word for one it caught and reports itself
     * @param  array<string, string|int|float|bool>  $tags  for this event alone, on top of the run's (Errors::tag)
     * @param  list<string>|null  $fingerprint  the host's own grouping for this event
     */
    public function capture(Throwable $e, ?string $level = null, array $tags = [], ?array $fingerprint = null): void
    {
        if ($this->capturing || isset($this->seen[$e])) {
            return;
        }

        $this->capturing = true;
        $this->seen[$e] = true;

        try {
            $exceptions = $this->builder()->exceptions($e);
            $event = $this->payload($e::class, $exceptions, self::level($level) ?? ($e instanceof FatalError ? 'fatal' : 'error'), $tags, $fingerprint);
            $this->state['reference'] = self::referenceFor($event['event_id']);
            $this->sink->put($event);
        } catch (Throwable $failure) {
            Log::warning('My Beast errors: could not capture an exception', ['reason' => $failure->getMessage()]);
        } finally {
            $this->capturing = false;
        }
    }

    /**
     * Something the host reports in words, with no exception: "the feed answered with no items". An event like any
     * other - grouped by where it was said and what it says, with the steps before it.
     *
     * @param  array<string, string|int|float|bool>  $tags
     * @param  list<string>|null  $fingerprint
     */
    public function message(string $text, ?string $level = null, array $tags = [], ?array $fingerprint = null): void
    {
        if ($this->capturing || trim($text) === '') {
            return;
        }

        $this->capturing = true;

        try {
            $frames = $this->builder()->backtrace(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 60));
            $event = $this->payload('Message', [['class' => 'Message', 'message' => Scrubber::text($text), 'frames' => $frames]], self::level($level) ?? 'warning', $tags, $fingerprint);
            $this->state['reference'] = self::referenceFor($event['event_id']);
            $this->sink->put($event);
        } catch (Throwable $failure) {
            Log::warning('My Beast errors: could not capture a message', ['reason' => $failure->getMessage()]);
        } finally {
            $this->capturing = false;
        }
    }

    private function builder(): StackTraceBuilder
    {
        return new StackTraceBuilder($this->app->basePath(), (int) ($this->config['context_lines'] ?? 5));
    }

    /**
     * A console run nobody named yet - it failed before its command started (a provider's boot), or it is a script of
     * the host's own: the command's name alone, when the first word looks like one. Never what follows it - an
     * argument is anything a person typed (`users:reset jane@example.com`, `--token=…`), and this goes in the event.
     */
    private static function consoleRun(): string
    {
        $command = $_SERVER['argv'][1] ?? null;

        return is_string($command) && preg_match('/^[A-Za-z][A-Za-z0-9:_-]{0,79}$/', $command) === 1 ? 'artisan '.$command : 'artisan';
    }

    private static function level(?string $level): ?string
    {
        return in_array($level, ['warning', 'error', 'fatal'], true) ? $level : null;
    }

    /**
     * @param  list<array{class: string, message: string, frames: list<array<string, mixed>>}>  $exceptions
     * @param  array<string, mixed>  $tags
     * @param  list<string>|null  $fingerprint
     * @return array<string, mixed>
     */
    private function payload(string $class, array $exceptions, string $level, array $tags, ?array $fingerprint): array
    {
        $request = $this->app->bound('request') ? $this->app->make('request') : null;
        // "In a request" = a route matched; runningInConsole() alone is also true for HTTP tests.
        $console = $this->app->runningInConsole() && $request?->route() === null;
        $http = $console ? null : $this->requestContext();
        $job = $this->breadcrumbs->context()['job'] ?? null;
        $transaction = $this->breadcrumbs->transaction() ?? ($console ? self::consoleRun() : null);
        $recording = $console ? null : $request?->header('X-Recording-Id');
        $who = $this->identity->resolve();
        $release = Release::current($this->config['release'] ?? null, $this->app->basePath());
        $environment = Contract::environment($this->config['environment'] ?? $this->app->environment());
        $livewire = $this->breadcrumbs->context()['livewire'] ?? null;

        // The run's own tags and this event's: the host's facts first, then the SDK's, which a host's never replaces.
        foreach ($tags as $name => $value) {
            if (is_string($name) && (is_scalar($value) || $value === null)) {
                $this->breadcrumbs->tag($name, $value);
            }
        }

        $fingerprint = $fingerprint ?? $this->breadcrumbs->fingerprint();
        $fingerprint = $fingerprint === null ? null : array_values(array_filter(array_map(fn (mixed $part): string => mb_substr((string) $part, 0, 200), array_slice($fingerprint, 0, 10)), fn (string $part): bool => $part !== ''));

        return [
            'event_id' => (string) Str::uuid7(),
            'occurred_at' => now()->format('Y-m-d\TH:i:s.vP'),
            'platform' => 'php',
            'level' => $level,
            'exception_class' => $class,
            'message' => $exceptions[0]['message'],
            'exceptions' => $exceptions,
            'transaction' => $transaction,
            'request_method' => $console ? null : $request?->method(),
            'request_url' => $console ? null : Scrubber::url($request?->getRequestUri()),
            'request_id' => $this->requestId($console ? null : $request),
            'subject' => Contract::id($who?->subject, 'subject'),
            'account' => Contract::id($who?->account, 'account'),
            'internal' => $who?->internal ?? false,
            'environment' => $environment,
            'release' => $release,
            'server' => Server::name($this->config, $environment),
            'fingerprint' => $fingerprint === [] ? null : $fingerprint,
            'context' => array_filter([
                'runtime' => [
                    'php' => PHP_VERSION,
                    'laravel' => $this->app->version(),
                    'sapi' => PHP_SAPI,
                    'os' => PHP_OS_FAMILY,
                    'memory_peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
                ],
                'breadcrumbs' => $this->breadcrumbs->all(),
                'request' => $http,
                'job' => $job,
                'livewire' => $livewire,
                'contexts' => $this->breadcrumbs->facts() ?: null,
                'recording' => is_string($recording) && Str::isUuid($recording) ? $this->recording($recording, $request?->header('X-Recording-At')) : null,
                'tags' => array_merge($this->breadcrumbs->tags(), $this->ownTags($environment, $release, $transaction, $job, $console, $http, $livewire)),
            ], fn (mixed $value): bool => $value !== null),
        ];
    }

    /**
     * The SDK's own tags: what was running and where (their names are OWN_TAGS). A host's tag of the same name
     * gives way to these.
     *
     * @param  array<string, mixed>|null  $job
     * @param  array<string, mixed>|null  $http
     * @param  array<string, mixed>|null  $livewire
     * @return array<string, string>
     */
    private function ownTags(string $environment, ?string $release, ?string $transaction, ?array $job, bool $console, ?array $http, ?array $livewire): array
    {
        return array_filter([
            'environment' => $environment,
            'release' => $release,
            'transaction' => $transaction,
            'runtime' => 'php '.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION,
            'handled_by' => $job ? 'queue' : ($console ? 'cli' : 'http'),
            'route' => $http['route'] ?? null,
            'action' => $http['action'] ?? null,
            'queue' => $job['queue'] ?? null,
            'livewire' => $livewire['component'] ?? null,
        ]);
    }

    /**
     * What the request was doing - by NAME only: route, controller action, parameter names and the submitted field
     * names. Never values.
     *
     * @return array<string, mixed>|null
     */
    private function requestContext(): ?array
    {
        try {
            $request = $this->app->make('request');
            $route = $request->route();

            return [
                'route' => $route?->getName(),
                'uri' => $route ? '/'.ltrim($route->uri(), '/') : null,
                'action' => $route ? self::shortAction($route->getActionName()) : null,
                'params' => $route ? array_keys($route->parameters()) : [],
                'fields' => array_slice(array_map('strval', array_keys($request->except(['_token', '_method']))), 0, 40),
                'files' => array_slice(array_keys($request->allFiles()), 0, 10),
                'kind' => match (true) {
                    $request->hasHeader('X-Inertia') => 'inertia',
                    $request->expectsJson() => 'json',
                    default => 'page',
                },
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The recording the request came from (`X-Recording-Id`, @mybeast/sessions) and how far into it the request left
     * the browser (`X-Recording-At`, ms; up to a day): the moment the issue page opens the replay at.
     *
     * @return array{id: string, at_ms?: int}
     */
    private function recording(string $id, mixed $at): array
    {
        $recording = ['id' => strtolower($id)];

        if (is_string($at) && ctype_digit($at) && strlen($at) <= 8 && (int) $at <= 86_400_000) {
            $recording['at_ms'] = (int) $at;
        }

        return $recording;
    }

    /**
     * The id the host's log lines of this run carry, so the issue page opens exactly them in Logs. There is no answer
     * yet to read X-Request-Id from: mybeast/logs-laravel shares its id in Laravel's hidden Context (a request's, a
     * queued job's - the one of the request that queued it - or a command's), read here by its key without requiring
     * that SDK; else the request's own header, when a proxy set one. One that does not fit, none.
     */
    private function requestId(?Request $request): ?string
    {
        try {
            $id = Context::getHidden(self::LOGS_REQUEST_ID);
        } catch (Throwable) {
            $id = null;
        }

        if (! is_string($id) && $request !== null) {
            $id = $request->header((string) ($this->config['request_id_header'] ?? 'X-Request-Id'));
        }

        return is_string($id) && preg_match(self::REQUEST_ID, $id) === 1 ? $id : null;
    }

    /** "App\Http\Controllers\PropertyController@store" → "PropertyController@store". */
    private static function shortAction(string $action): string
    {
        return str_contains($action, '@')
            ? class_basename((string) strtok($action, '@')).'@'.substr($action, strpos($action, '@') + 1)
            : class_basename($action);
    }
}
