# mybeast/errors-laravel

The Laravel SDK of **Errors** (services.my-beast.com/errors). It works on PHP ≥ 8.2 with Laravel 12 and 13.

It does six things:
- captures every reported exception, scrubbed, and sends it to the service;
- measures requests and queued jobs for the Performance tab, once the host turns it on;
- hands browser pages their config and a signed client token;
- tells the service about releases (source maps, "it's live");
- receives the service's webhooks;
- erases a person's or an account's errors when the host asks.

Session recording is a separate product with its own SDK: `mybeast/sessions-laravel`.

## Install

```bash
composer require mybeast/errors-laravel
php artisan vendor:publish --tag=mybeast-errors-config
```

```dotenv
MYBEAST_ERRORS_URL=https://services.my-beast.com/errors
MYBEAST_ERRORS_PUBLIC_KEY=pk_…
MYBEAST_ERRORS_SECRET=sk_….…
MYBEAST_ERRORS_SIGNING_KEY=sig_….…
MYBEAST_ERRORS_WEBHOOK_SECRET=whsec_….…
MYBEAST_ERRORS_ENVIRONMENT=production   # one of the project's environments: development, staging, production
# MYBEAST_ERRORS_RELEASE=<build>   default: APP_RELEASE, else the git commit (read from .git)
# MYBEAST_ERRORS_SERVER=<name>   default: the host name; none on a laptop (see "Which server")
```

**Where the values come from.** id makes the keys with the project, and Secrets keeps these lines, filled in, in each
of the project's environments: Secrets → the environment → Download .env is the whole block, with the other products'
lines. A key made by hand is on the project's **Settings → Keys** (`services.my-beast.com/<workspace>/<project>/settings/keys`):
a server secret is shown once, when made; the signing key and the webhook secret again with Show.

**The environment** is where this copy of the app runs, so each copy sets its own and Secrets doesn't hold it. Left
out, it is `APP_ENV`: `local` on a developer's machine, a name the project doesn't list, so those errors show apart
from its environments. Set `development` there.

While the URL or the secret is missing or malformed, nothing is captured or sent. The SDK never throws at boot and
never breaks a page. In tests, set `MYBEAST_ERRORS_ENABLED=false` (phpunit.xml) or use `Errors::fake()`.

**Is it connected?** `php artisan mybeast:errors-test` prints what is set, checks in with the service at once and says
whether Errors heard this app (its project and environment) or why not - a refused secret in so many words. No error is
sent, so nobody is alerted. After that the app checks in once an hour (`POST /v1/checkins`,
`schemas/v1/checkin.schema.json`), so the project's overview can tell an app with no errors from one that cannot
reach it. Where Laravel's scheduler runs, the check-in is its beat, and the project hears when an environment goes
quiet. A server with no scheduler checks in when a request ends: it is heard when it is used, and its silence is no
alarm.

## Errors: nothing to write

The SDK hooks the exception handler's `reportable()`, so Laravel's `dontReport` list still applies. Every reported
exception becomes an event (`schemas/v1/error-event.schema.json`) with:
- the exception chain, with source lines around your own frames;
- the last 30 breadcrumbs: SQL **without values**, log lines, the route or job;
- the route, the action, and parameter and field **names** (never values);
- the release, the environment, and who it happened to: the signed-in person's id, also on a page without the `auth`
  middleware (ids only - a subject or account that is not one, an e-mail say, is left off with one line in the log, and
  the error still goes; an environment name is made one: "EU.prod" is `eu-prod`);
- the request's id as your log lines carry it, so the issue opens exactly those lines in My Beast logs: the one
  `mybeast/logs-laravel` gives the request (and the jobs it queues) when you have it - neither SDK requires the other -
  else the request's `X-Request-Id` from a proxy (`MYBEAST_ERRORS_REQUEST_ID_HEADER`).

E-mails, IBANs, personal ids, phone numbers and tokens are scrubbed before anything leaves, source lines included -
and in a URL's path too: `/reset-password/9f8e…` leaves as `/reset-password/[token]`, ids stay readable. SQL
breadcrumbs lose what raw SQL wrote into them, a database error keeps the driver's code ("General error: 1 no such
table"), and under Octane each request starts with a clean trail. The service scrubs again.

A key of a kind My Beast knows (Stripe, AWS, GitHub, Slack, OpenAI, Anthropic, Google, Telegram, Paddle, a private
key, a JWT, My Beast's own) leaves as its kind, `[secret:stripe]`, before anything else: the issue says which key to
rotate and where it was, and nothing of the key leaves.

**Sending:**
- An event goes to a spool file first, never the database (which may be what failed).
- The spool is sent right after the response and after each queued job - two batches of 50, each with a 3 second
  limit, after the browser has its answer.
- What that could not send (the service was away, a burst of more than 100) goes every minute with
  `mybeast:errors-flush`, which the SDK puts on the scheduler.
- **No scheduler? Nothing to set up.** Where the scheduler's flush has not run for three minutes - a server with
  none, or an `api` container whose scheduler lives in another one with a disk of its own - the end of a later
  request, job or command sends what waits (the pages' errors this app received too, with receiving on), the
  performance samples and the hourly check-in instead: at most once in 15 seconds
  (`MYBEAST_ERRORS_CATCH_UP_SECONDS`; 0 leaves it all to the scheduler), and once a minute while the service is
  away.
- **A request that dies is reported too**: out of memory, out of time. Laravel reports such an error from PHP's
  shutdown, with no terminating step after it, so the dying process sends what it captured as its last act. For a
  request out of memory the SDK raises the memory limit by 16 MB at that moment
  (`MYBEAST_ERRORS_OUT_OF_MEMORY_ROOM_MB`; 0: never) - without room there is no report, and often no line in
  Laravel's own log either.
- While the service is away, events wait in the spool (at most 5 000 files). In a container the spool is the
  container's own disk: what waits there when the container is replaced goes with it, unless
  `MYBEAST_ERRORS_SPOOL_PATH` names a volume.
- Past the project's monthly limit (its package's), the service refuses the rest of the month's events and samples
  as `monthly-limit`. They are dropped, and the log says so once a month, and once when the service takes them again.

**Scheduled tasks are watched by themselves.** Each run of a task on Laravel's scheduler - when it started, how long
it took, how it ended - and the schedule itself (each task's command, its cron line and time zone) go to Errors with
the scheduler's minutely flush. Errors then says so when a task did not run, failed or keeps being skipped: nothing
to add to your schedule, no heartbeat to set up per task. No names of people, and nothing a task printed.
`MYBEAST_ERRORS_TASKS=false` leaves the scheduler unwatched.

**A job whose process died is reported too.** A queued job killed while it ran - past its container's memory, past
`--timeout`, by a stop that didn't wait, by `exit()` in its code - raises no error, so there was nothing to report.
While a job runs the SDK keeps a small mark in the spool's `running/` folder (the job's class, its try, its queue,
when it started, its memory at its last step and its last steps - never its payload); when the job ends, however it
ends, the mark goes. A mark whose process is gone is reported once, at the next worker's start or by
`mybeast:errors-flush`: "Died while running App\Jobs\ImportFeed (try 2): the process was killed and raised no error. It
ran at least 41 s and held 512 MB at its last step". A job still running is never reported: on its own server its
process holds a lock; a mark of another server's, in a spool on a shared volume, only once it is older than its
timeout and a minute. Laravel's `MaxAttemptsExceededException` for such a job says how many of its tries died. In a
container the spool belongs on a volume (`MYBEAST_ERRORS_SPOOL_PATH`), so the next container finds what the last
one left. Errors shows them once the project turns on "Jobs that died" in its settings.
`MYBEAST_ERRORS_DIED_JOBS=false` keeps no marks.

**A queued job that failed a try says whether it recovered.** A failed try's event carries the job's uuid and how
the try ended: `retried` (back on the queue, with the seconds until its next try) or `failed` (it isn't tried
again). A job that works on try 2 or later leaves a small note - its uuid, its class and the try - which the flush
sends to Errors, so an issue says "Recovers on retry: 47 of 50 jobs, usually on try 2" and names the jobs that
never did. Not on the sync queue, which never tries a job again. No note counts against the month's events.
`MYBEAST_ERRORS_JOBS=false` sends no notes and marks no tries.

**A Livewire page is named by its component.** Every Livewire page - a whole Filament panel - posts to one route,
so by the route alone every error of a back office happened in "the same place". The SDK reads which component the
request is for and which method it calls (`livewire admin.orders-table::delete`): names from your own code, never
the component's state or what was typed. Performance lists such a request as `LIVEWIRE admin.orders-table delete`.

**The steps before an error** also hold what the app sent out: its calls to other services (the host, a scrubbed
path, the status, how long - never a body, a header or a query's values), the e-mails and notifications it sent (by
their class, never a subject or a recipient) and the jobs it queued. Often the cause stands right there: `POST
api.example.com/emails → 429`. A job run on the sync queue is one more step of its request.

```php
use MyBeast\Errors\Laravel\Capture\Identity;
use MyBeast\Errors\Laravel\Facades\Errors;

// AppServiceProvider::boot() - who it happened to, as ids: never a name or an e-mail. Without it, the signed-in
// person's id goes, read from the session when nothing has loaded them yet.
Errors::identifyUsing(fn (): ?Identity => auth()->check()
    ? new Identity(subject: (string) auth()->id())
    : null);

// Your own rule for personal data, after the built-in ones.
Errors::scrubUsing(fn (string $text): string => preg_replace('/\bCUST-\d+\b/', '[customer]', $text));

// The reference a customer can quote ("mention reference 7F3A9C21") - set before anything is sent.
$reference = Errors::lastReference();
```

**From your own code**, when you know more than the SDK can see:

```php
// A fact to tell this request's or job's errors apart by. Never a person.
Errors::tag('region', 'eu');
Errors::context('import', ['file' => 'feed.xml', 'row' => 412]);   // your own facts about the moment, scrubbed
Errors::breadcrumb('Chose the yearly plan');                        // a step of your own among the steps before

// An exception you caught and handled, worth knowing about all the same.
Errors::capture($e, level: 'warning', tags: ['feed' => 'partners']);

// Something worth an issue that is no exception.
Errors::message('The partners feed came back empty', level: 'warning');

// Your own grouping, when you know two errors are one cause (or one error is two).
Errors::capture($e, fingerprint: ['feed-timeout', $feed->name]);
```

A tag's name is a lower-case word of up to 32 characters (letters, digits, `.`, `_`, `-`), at most 20 a run; one
named like the SDK's own (`environment`, `release`, `route` …) gives way to it. A job starts without the tags of
the request that queued it.

**No person in a report.** For an app whose users' data may not leave where it runs: `MYBEAST_ERRORS_SENDS=no_person`,
under "Receive at your own address" below. The error itself still arrives.

`Identity` also takes `account` (the team or workspace they work in) and `internal` (`true` for your own staff) if
your users have them: `account: (string) auth()->user()->team_id`, `internal: (bool) auth()->user()->is_staff`.
Unlike the default, `auth()` loads the user when nothing has yet: one query, and if that fails too (the error may be
the database's), the event goes without them.

## Receive at your own address

By default a page sends its errors straight to My Beast, and your server sends its own. Three settings change what
leaves your server and how. All are off until you write them.

```dotenv
MYBEAST_ERRORS_SENDS=full                 # or no_person, or nothing
MYBEAST_ERRORS_RECORD_CHANNEL=stderr      # a log channel of yours: every report, whole, before anything is sent
MYBEAST_ERRORS_RECEIVE=true               # the pages send to this app, and this server passes on
MYBEAST_ERRORS_RECEIVE_ORIGINS=https://app.example.com,https://www.example.com
```

**What leaves** (`MYBEAST_ERRORS_SENDS`):

| | Your server sends |
|---|---|
| `full` | Every report as it is. The same as leaving the line out. |
| `no_person` | What broke, without who it happened to: no `subject`, no `account`, no request id, the route's pattern for the path (`/leases/{lease}`), and every id out of every text ("Lease [n] of user [n] is gone"). Stack frames stay. What your own code added (a tag, `Errors::context`, a breadcrumb's facts, a fingerprint) goes by the same rule: ids out, numbers of three digits or more among them. An error that had a person says so (`person: withheld`), and its issue reads "People aren't counted here", not "0 customers hit". |
| `nothing` | No call to My Beast at all, the hourly check-in included. Reports are kept in the record and nowhere else, so this needs `MYBEAST_ERRORS_RECORD_CHANNEL`. |

A word that is none of the three switches the SDK off and says so in the log: a typo must not send. No rule finds
a name written in plain words: under `no_person`, keep names out of your own tags and facts.

`no_person` and `nothing` hold for a page only with receiving on (below). A page that sends straight to My Beast
sends everything, so without receiving `clientConfig()` and `guestConfig()` answer null under them, and the pages
send nothing.

**The record** (`MYBEAST_ERRORS_RECORD_CHANNEL`) is a channel from your `config/logging.php`. Each report is one
entry, `mybeast.error`, with the whole report as its context, written before the report is stripped or sent. Name a
channel that stays on your server or in your own cloud. Never one that ships its lines elsewhere: with
`mybeast/logs-laravel` installed, keep its channel out of this one's stack. Laravel's own line format writes a
stack's line breaks as line breaks, so there an entry is several lines; give the channel a JSON formatter
(`'formatter' => Monolog\Formatter\JsonFormatter::class`) where each report must be one line, as a log collector
reads it.

**Receiving** (`MYBEAST_ERRORS_RECEIVE=true`) adds a route, `POST mybeast/errors/v1/browser-errors`, that takes
exactly what `@mybeast/errors` sends My Beast. `Errors::clientConfig()` and `guestConfig()` then hand the page this
app's address as its `url`, so a page that takes its config from them needs no change. A page that builds its config
by hand names `https://<this app>/mybeast/errors` as `url`.
- The route checks the page's origin against `MYBEAST_ERRORS_RECEIVE_ORIGINS`, the public key, the size and the
  shape, and answers as My Beast does (202, 403, 413, 400). It reads who it was from the client token with your
  signing key. A token that doesn't hold makes a guest's report, never a lost one. What the page's own code said -
  a level, tags, its own grouping, a cause - is kept and passed on with the rest.
- The report is written to the record, then waits in a spool of its own and is passed on right after the response
  and every minute, with your server secret. Under `no_person` it is stripped first; under `nothing` it stays in
  the record.
- The visitor's address never reaches My Beast. It is read here by the rate limit alone (120 a minute from one
  address, 6 000 in all). Behind a balancer, trust your proxy (`TrustProxies`), or every visitor shares one address.
- **Receiving needs `MYBEAST_ERRORS_SENDS` said in so many words.** Asked for and not on (a line left out, no origin
  listed), the route isn't there, the pages get no config and send nothing, and the log says which line is missing,
  once an hour. `php artisan mybeast:errors-test` says it at once.
- **The price:** when this app is down, its pages' errors about that have nowhere to go. Sent straight to My Beast
  they would arrive.

**While My Beast can't be reached**, reports wait in their spools - also when something else answers in its
place (a redirect, a page): only My Beast's own answer takes a report. After a send that got no answer, a request
doesn't try again for a minute; the scheduler's `mybeast:errors-flush` still tries every minute, and where no
scheduler runs it, the end of a later request does once that minute has passed. In a container,
keep `storage/app/private` on a volume that outlives a release, or what waits is lost with the container.

## Performance: off until you turn it on

```dotenv
MYBEAST_ERRORS_PERFORMANCE=true
# MYBEAST_ERRORS_PERFORMANCE_SAMPLE_RATE=0.1   the share of ordinary requests and jobs sent
# MYBEAST_ERRORS_PERFORMANCE_SLOW_MS=1000      every one at least this slow is sent too
```

It works only while errors are sent (the URL and the server secret are set). With it on, the SDK measures every request
and queued job (`schemas/v1/transaction.schema.json`) and keeps a share of the ordinary ones plus every slow or failed
one:
- a request is named by its route (`GET /posts/{post}`), never its URL, and a job by its class;
- its duration, its status, and how many database queries it ran and how long they took;
- its ten heaviest queries by **shape**: the SQL with every value taken out, and an IN list cut to `(?)`;
- an **N+1**: one query shape run 5 times or more, with the line of your code that ran it
  (`app/Http/Controllers/PostController.php:24`, or the Blade view);
- its outgoing HTTP calls, by host (the SDK's own calls to the service are left out).

**It never slows a request:**
- The measuring is a few counters per query.
- A kept sample is written to its own spool after the response has gone out.
- `mybeast:errors-flush` sends the spool every minute - or, on a server with no scheduler, the end of a request
  does, after its response ("Sending", above).

On a page with 26 queries, measuring added about 0.05 ms to the response at the default 10 % (0.15 ms with every
request kept).

A job run on the sync queue inside a request is measured on its own and also counts in the request. With performance off,
nothing is hooked at all.

## Counts: how many requests a fix met

```dotenv
# MYBEAST_ERRORS_COUNTS=false   on while errors are sent; false counts nothing
```

While errors are sent, the SDK counts exactly what your app served and ran, minute by minute
(`schemas/v1/counts.schema.json`), so Errors can say "Confirmed fixed: 1,240 requests to POST /orders since release 2,
where 1 in 40 used to fail" and when a route's 422s jumped after a release:
- every request by its route - its method and pattern (`POST /orders`, `GET /posts/{post}`), never its URL; a
  Livewire call by its component; the requests no route answered (a 404, a 405) together, with no path at all;
- and by its status: each 4xx by itself (422, 419, 404, 403, 405, 429…), the others as 2xx, 3xx, 5xx;
- every attempt of a queued job by its class: processed or failed;
- the release it ran in. Never a path, an id, a header, a body or who it was.

The SDK's own routes are not counted. Counts are summed in the process, written after the response has gone out (a
worker's job: right after it) as one line appended to the minute's file, and `mybeast:errors-flush` sends each minute
that ended as one batch - or, on a server with no scheduler, the end of a later request does ("Sending", above). They
never count against your month's events.

**What it costs:** about 1.5 µs before the response (Laravel's `RequestHandled` event reaching the counter) and 3 µs
after it (one append under a lock) per request; about 3 µs per queued job. A whole request to a route that answers a
word took 152 µs with counting and 144 µs without (Linux, PHP 8.4 with opcache; the median of 7 rounds of 1,000).
The minutely flush sums a minute of 60,000 requests (a 1.9 MB file) in about 30 ms.

## The browser's config

```php
// An Inertia shared prop, or a Blade layout (below).
'errors' => $user
    ? Errors::clientConfig(subject: $user->id) // also account: and internal: (a bool), if your users have them
    : Errors::guestConfig(),
```

The result is `{url, key, env, release, token, expires_at, token_url}` for a signed-in page, or `{url, key, env,
release}` for a guest's - also when the subject is not an id (it never throws while a page renders). It is `null`
while the SDK is off. Hand it to `@mybeast/errors`' `init()`.

A token lives `token_ttl` (30 minutes). A page left open asks `GET /mybeast/errors/token` (`token_url`, in the web
group: the person's own session decides who) for a fresh one two minutes before it runs out, so its errors stay that
person's instead of turning into a guest's. `MYBEAST_ERRORS_TOKEN_PATH` moves it; `false` in the config turns the route
off.

In a Blade layout, hand it over as JSON before the page's script:

```blade
@use('MyBeast\Errors\Laravel\Facades\Errors')
<script>window.myBeast = @json(['errors' => auth()->check() ? Errors::clientConfig(subject: auth()->id()) : Errors::guestConfig()]);</script>
@vite('resources/js/app.js')   {{-- there: init(window.myBeast.errors) --}}
```

**List the page's origin.** A browser sends only from an origin the project lists, as the address bar shows it
(`https://app.example.com`, and `http://localhost:8000` for your own machine): the project's Settings → Browser
origins, in Errors or in Sessions - it is one list for the project. From any other origin the browser gets no answer
and nothing arrives.

## Releases

Run this in your deploy, once the new release serves requests:

```bash
php artisan mybeast:errors-release   # --release=<build> --environment=<env> --sourcemaps=<dir> --files-only
```

- It uploads the browser bundle's source maps (`*.js.map` under `config('mybeast-errors.sourcemaps_path')`). Build
  with Vite `sourcemap: 'hidden'` and move the maps out of `public/`.
- Then it tells the service the release is live there. "It's fixed" notices waiting for a newer release go out at
  that moment.
- With it go the packages the release runs, so an issue it brought says which changed ("Release r2 changed 3
  packages since r1: guzzlehttp/guzzle 7.9.2 → 7.10.0 is in this stack"). They are read from `composer.lock` - what
  runs in production - and the front end's `package-lock.json`, `pnpm-lock.yaml` or `yarn.lock`, whole: its build
  bundles what devDependencies name. Names and versions only, each marked when the app asks for it itself or it is
  only for development; never an address, a hash or a token from a lock file. A branch is sent with the start of its
  commit (`dev-main a1b2c3d`).

```bash
php artisan mybeast:errors-release --packages-dev        # Composer's development packages too
php artisan mybeast:errors-release --lock=composer.lock --lock=frontend/pnpm-lock.yaml   # these files instead
php artisan mybeast:errors-release --no-packages         # none
```

- A lock file that can't be read is said and left out, and a list the service doesn't take is said and the release
  is said live again without it: a deploy never stops for its packages. More than 5,000 packages, or more than fit
  in the service's 1 MB, and the ones the app asks for itself go first; the rest are left out and the list says so.

## Which server

Every error, the hourly check-in and the scheduler's report say which server, pod or container they came from, so an
issue can show its split by server and say "Only on worker-3" when one server has nearly all of it while the others
did the same work.

- **The name** is `MYBEAST_ERRORS_SERVER` when it is set (`worker-3`), else the host name. `false` sends none. At most
  64 characters of letters, digits and `. _ : -`; anything else becomes `-`.
- **A person's own computer sends none by itself**: in the `local` or `development` environment, or on macOS or
  Windows, a host name is often its owner's ("Janes-MacBook-Pro"). Set the variable there to send one.
- **A container** is named by its id unless told otherwise, a new one with each deploy. The issue's page then shows
  the five biggest and "and N more", and the hint compares only servers that ran the same release, so a deploy's new
  names never count as "the others". A name that stays with the replica reads better:
  - Kubernetes: nothing to set. A pod's host name is its name (`api-7d9f8b6c4-x2k9p`), a StatefulSet's stays
    (`worker-0`).
  - Docker Swarm: `MYBEAST_ERRORS_SERVER: "{{.Service.Name}}-{{.Task.Slot}}"` in the service's `environment`
    (`shop_api-1`, `shop_api-2`).
  - Docker Compose with one container a service: `MYBEAST_ERRORS_SERVER: api`, or the service's `hostname:`.

The browser sends no server.

## Webhooks: "tell them we're on it / it's fixed"

The service knows people only by id, so it asks you to tell them. With `MYBEAST_ERRORS_WEBHOOK_SECRET` set, the SDK
answers `POST /mybeast/errors/webhook` (`MYBEAST_ERRORS_WEBHOOK_PATH`). It checks `X-MyBeast-Signature` and refuses
anything older than five minutes, then fires an event:

```php
Event::listen(\MyBeast\Errors\Laravel\Events\CustomersShouldBeNotified::class, function ($notice) {
    // $notice->kind: 'working-on-it' | 'fixed'; $notice->people: [{subject, account, last_at, method, path}, …]
    // A delivery not answered 2xx comes again with the same $notice->deliveryId: act once per id.
});
```

Set the project's webhook URL in Errors: Settings → Events, links and webhook.

## Erasing a person or an account

When an account is closed (or a person asks), erase what the service keeps of them - it needs the server secret
(`MYBEAST_ERRORS_SECRET=sk_….…`):

```php
$erased = Errors::eraseSubject($user->id);       // a person: their events, what they were told, their webhook entries, an internal mark
$erased = Errors::eraseAccount($user->team_id);  // an account (a team, a workspace): every event in it, whoever it happened to
// how many rows went or were emptied; null while the SDK is off or has no secret
```

Each throws `MyBeast\Errors\Laravel\ErasureFailed` when the service does not confirm it: call them from a queued job
with retries, so an erasure is never lost to a network blip. Errors still waiting in the spool when it runs (the last
minute's, the closing request's own) reach the service after it and are kept: delay the job a few minutes, or erase
again then - an erasure that finds nothing answers 0.

## In your tests

```php
$fake = Errors::fake();
report(new RuntimeException('boom'));
$fake->assertCaptured(fn (array $event) => $event['message'] === 'boom');
```

## Working on this SDK

For whoever changes the SDK, in its repository: the Composer download leaves `workbench/` and the tests out, and the
demo's steps use My Beast's own local checkout.

### The demo app

`workbench/` is a small Laravel app with this SDK and performance on (Orchestra Workbench). It has a page with an N+1
(`/posts/n-plus-one`), the same page eager-loaded (`/posts`), a slow page, an outgoing call, and two queued jobs, one with
an N+1 and one that fails.

1. Open the project in Errors locally (http://localhost:8024/errors; projects come from id) and make a server secret
   in its Settings → Keys.
2. Copy `workbench/.env.example` to `workbench/.env` and paste the secret (git leaves `.env` out).
3. Run the demo:

```bash
composer demo                                   # builds its database, asks for every page, sends what was measured
vendor/bin/testbench serve --port=8022          # or click through it yourself
vendor/bin/testbench mybeast:errors-flush       # then send what it measured
```

Then open the project's **Performance** tab.

`vendor/bin/testbench` leaves a copy of `workbench/.env` in testbench's skeleton (`vendor/orchestra/testbench-core/laravel/`).
The test suite ignores it: `phpunit.xml` forces its own values.

### Contract

`schemas/` is a copy of the Errors module's, `services/schemas/errors`. `SchemaCopyTest` fails when the two differ.

```bash
composer install && vendor/bin/phpunit
```

### Releasing

Add the version to `CHANGELOG.md`, then tag it: `git tag v0.2.0 && git push --tags`. Packagist reads the tag through
its GitHub hook; there is no version in `composer.json`. The Tests workflow runs on the tag as on every push: PHP 8.2
to 8.5 against Laravel 12 and 13 (Laravel 11 has unfixed advisories, so Composer will not install it).
