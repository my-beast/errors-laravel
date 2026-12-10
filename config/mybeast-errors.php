<?php

declare(strict_types=1);

/*
 * My Beast errors: this app's errors, sent to services.my-beast.com/errors. Every key and URL comes from the project's
 * page there (its setup guide shows the .env block: the Overview until Errors first hears the app, then "Setup
 * guide"; Settings shows the secret lines to admins).
 *
 * Missing or malformed values switch the SDK off - it never throws at boot and never breaks a page.
 */
return [
    // false switches everything off (tests, a local checkout without the service).
    'enabled' => (bool) env('MYBEAST_ERRORS_ENABLED', true),

    // The service, e.g. https://services.my-beast.com/errors (no trailing slash needed).
    'url' => env('MYBEAST_ERRORS_URL'),

    // pk_…: names the project in the browser. Not a secret.
    'public_key' => env('MYBEAST_ERRORS_PUBLIC_KEY'),

    // sk_….…: this server's secret for sending errors and calling the service's API.
    'secret' => env('MYBEAST_ERRORS_SECRET'),

    // sig_….…: signs the client tokens browser pages carry. Keep it on the server only.
    'signing_key' => env('MYBEAST_ERRORS_SIGNING_KEY'),

    // whsec_….…: checks what the service sends back (POST {webhook_path}). Unset: no webhook route.
    'webhook_secret' => env('MYBEAST_ERRORS_WEBHOOK_SECRET'),
    'webhook_path' => env('MYBEAST_ERRORS_WEBHOOK_PATH', 'mybeast/errors/webhook'),

    // Sent with everything: production, staging, local, …
    'environment' => env('MYBEAST_ERRORS_ENVIRONMENT', env('APP_ENV', 'production')),

    // The release (build) this process runs; unset = the git commit, read from .git (no shell).
    'release' => env('MYBEAST_ERRORS_RELEASE', env('APP_RELEASE')),

    // Which server, pod or container this is, so an issue can say "only on worker-3": a name for it (worker-3), or
    // false to send none. Unset: the host's name - nothing on a person's own computer (the local or development
    // environment, macOS, Windows), whose name is often its owner's. A container's host name is its id, new with each
    // deploy: give it the orchestrator's name for it here (README, "Which server").
    'server' => env('MYBEAST_ERRORS_SERVER'),

    // A server error names its request as the app's log lines do, so its issue opens exactly them in Logs: the id
    // mybeast/logs-laravel gives it (nothing to set), else this header of the request, when a proxy sets one.
    'request_id_header' => env('MYBEAST_ERRORS_REQUEST_ID_HEADER', 'X-Request-Id'),

    // How long a client token lives, in seconds (at most 3600; the page gets a fresh one on every response, and a page
    // left open asks GET {token_path} for one before it runs out - false: no such route, the host renews it itself).
    'token_ttl' => (int) env('MYBEAST_ERRORS_TOKEN_TTL', 1800),
    'token_path' => env('MYBEAST_ERRORS_TOKEN_PATH', 'mybeast/errors/token'),

    // Where captured errors wait to be sent (files - never the database, which may be what failed).
    'spool_path' => env('MYBEAST_ERRORS_SPOOL_PATH', storage_path('app/private/mybeast-errors-spool')),

    // A server with no scheduler (or whose scheduler runs on another disk: an `api` container beside a `worker` one)
    // never runs the minutely mybeast:errors-flush. There the end of a request, a job or a command does its part -
    // what waits in the spool, the performance samples, the hourly check-in - at most once in this many seconds,
    // after the response has gone out, each call with a 3 second limit. Where the scheduler's flush ran in the last
    // three minutes nothing of this happens. 0: never, the scheduler does it all.
    'catch_up_seconds' => (int) env('MYBEAST_ERRORS_CATCH_UP_SECONDS', 15),

    // A request that runs out of memory is reported from PHP's shutdown, where nothing is left to report it with.
    // The memory limit is raised by this much at that moment, once (megabytes; 0: never - such a crash may then
    // leave no report and no log line).
    'out_of_memory_room_mb' => (int) env('MYBEAST_ERRORS_OUT_OF_MEMORY_ROOM_MB', 16),

    // Breadcrumbs kept per request or job, and lines of source around each in-app frame.
    'breadcrumbs' => 50,
    'context_lines' => 5,

    /*
     * What leaves this server (README, "Receive at your own address"):
     *   full       every report as it is - the same as leaving this unset;
     *   no_person  without who it happened to: no subject, no account, the route's pattern for the path, ids out
     *              of every text and of what the app's own code added (tags, context, a step's facts, a grouping);
     *   nothing    no call to the service at all: reports are kept in the record below, and nowhere else.
     * A word that is none of these switches the SDK off: a typo must not send.
     */
    'sends' => env('MYBEAST_ERRORS_SENDS'),

    // The record at home: a log channel (config/logging.php) every report is written to, whole, one line each, before
    // anything is sent. Name one that stays on this server or in its own cloud, never one that ships its lines
    // elsewhere. Unset: no record.
    'record_channel' => env('MYBEAST_ERRORS_RECORD_CHANNEL'),

    /*
     * Receiving: the pages send their errors to this app, and this server passes them on - so a visitor's address
     * never reaches the service, and what leaves is this server's to decide. Off until MYBEAST_ERRORS_RECEIVE=true,
     * and then on only with MYBEAST_ERRORS_SENDS said in so many words and the pages' origins listed; a line left
     * out keeps it off (the log says which), and the pages then send nothing at all.
     */
    'receive' => [
        'enabled' => (bool) env('MYBEAST_ERRORS_RECEIVE', false),

        // POST {path}/v1/browser-errors. Errors::clientConfig() hands the page this address as its `url`.
        'path' => env('MYBEAST_ERRORS_RECEIVE_PATH', 'mybeast/errors'),

        // The sites whose pages may send here, comma-separated: https://app.example.com,https://www.example.com
        'origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('MYBEAST_ERRORS_RECEIVE_ORIGINS', ''))))),

        // Reports a minute: from one address, and in all. Behind a balancer the app must trust its proxy
        // (TrustProxies), or every visitor shares the balancer's address.
        'per_minute' => ['address' => 120, 'key' => 6000],

        // Where received reports wait to be passed on.
        'spool_path' => env('MYBEAST_ERRORS_RECEIVE_SPOOL_PATH', storage_path('app/private/mybeast-errors-received')),
    ],

    /*
     * Performance (the service's Performance tab): how long requests and queued jobs take, their database queries
     * (shapes - never values), queries run once per row (N+1) and outgoing HTTP calls. Off until
     * MYBEAST_ERRORS_PERFORMANCE=true, and only while errors are sent (URL and server secret). Then a share of the
     * ordinary ones and every slow or failed one is measured into a spool of its own after the response has gone out,
     * and sent every minute by mybeast:errors-flush - never while a request waits.
     */
    'performance' => [
        'enabled' => (bool) env('MYBEAST_ERRORS_PERFORMANCE', false),

        // The share of ordinary requests and jobs sent: 0.1 = one in ten.
        'sample_rate' => (float) env('MYBEAST_ERRORS_PERFORMANCE_SAMPLE_RATE', 0.1),

        // Every request or job at least this slow is sent, in milliseconds.
        'slow_ms' => (int) env('MYBEAST_ERRORS_PERFORMANCE_SLOW_MS', 1000),

        // A query of one shape run this many times in one request or job is reported as an N+1.
        'n_plus_one' => 5,

        'spool_path' => env('MYBEAST_ERRORS_PERFORMANCE_SPOOL_PATH', storage_path('app/private/mybeast-errors-performance')),
    ],

    // mybeast:errors-release uploads these: the browser bundle's private source maps (Vite `sourcemap: 'hidden'`, moved out
    // of public/ after the build) and the fonts a page uses (globs; a leftover of the joint Recorder - replay now
    // belongs to Sessions, services.my-beast.com/sessions, so this moves there).
    /*
     * Scheduled tasks, watched by themselves: each run of a task on Laravel's scheduler - when it started, how long
     * it took, how it ended - and the schedule itself (each task's command, cron line and time zone) go to the
     * service, which says so when a task did not run, failed, or keeps being skipped. No names of people, nothing
     * a task printed. On while errors are sent; false: the scheduler is not watched.
     */
    'tasks' => [
        'enabled' => (bool) env('MYBEAST_ERRORS_TASKS', true),
        'spool_path' => env('MYBEAST_ERRORS_TASKS_SPOOL_PATH', storage_path('app/private/mybeast-errors-tasks')),
    ],

    /*
     * Queued jobs that failed a try and worked on a later one: a failed try's event says how the try ended (retried,
     * or failed for good), and a job that works on try 2 or later leaves a small note - its uuid, class and try - that
     * the flush sends to the service, which tells flaky jobs from broken ones on each issue. Never the sync queue.
     */
    'jobs' => [
        'enabled' => (bool) env('MYBEAST_ERRORS_JOBS', true),
        'spool_path' => env('MYBEAST_ERRORS_JOBS_SPOOL_PATH', storage_path('app/private/mybeast-errors-jobs')),
    ],

    /*
     * Exact counts, for the service's "Confirmed fixed" and a route's 4xx after a release: every request by its
     * route's pattern ("POST /orders", "GET /posts/{post}" - never a path with its ids; the requests no route answered
     * in one bucket, with no path at all) and its status (each 4xx by itself; 2xx, 3xx and 5xx as classes), every
     * attempt of a queued job by its class, minute by minute. Summed in the process, written after the response, sent
     * every minute by mybeast:errors-flush; never counted against the month. On while errors are sent; false: nothing
     * is counted.
     */
    'counts' => [
        'enabled' => (bool) env('MYBEAST_ERRORS_COUNTS', true),
        'spool_path' => env('MYBEAST_ERRORS_COUNTS_SPOOL_PATH', storage_path('app/private/mybeast-errors-counts')),
    ],

    'sourcemaps_path' => env('MYBEAST_ERRORS_SOURCEMAPS_PATH', storage_path('app/private/sourcemaps')),
    'fonts' => [],

    /*
     * A queued job whose process dies with it - killed past a memory limit by the kernel or a container, past its
     * --timeout by its own worker, by a stop that did not wait - raises no error. While a job runs, a small file in
     * the spool's `running` folder says so; a worker's start and the minutely flush report each one whose process is
     * gone, once. false: no such file, no such report.
     */
    'died_jobs' => (bool) env('MYBEAST_ERRORS_DIED_JOBS', true),
];
