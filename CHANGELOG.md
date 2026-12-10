# Changelog

## Unreleased

**A job whose process died.** This changes by itself with the update; Errors shows them once the project turns on
"Jobs that died" in its settings.

- A queued job killed while it ran - out of its container's memory, past `--timeout`, by a stop that didn't wait,
  by `exit()` - left nothing until now. While a job runs the SDK keeps a mark in the spool (`running/`), gone when
  the job ends in any way; a mark whose process is gone is reported once, at the next worker's start or by
  `mybeast:errors-flush`, as `JobDied`: "Died while running App\Jobs\ImportFeed (try 2): the process was killed and
  raised no error", with how long it ran and its memory at its last step. One issue a job.
- Laravel's `MaxAttemptsExceededException` for a job whose tries died says how many (`died_before`).
- A job still running is never reported: its process holds a lock on the mark (`flock`), which the kernel lets go
  when the process dies. A mark of another server's (a spool on a shared volume) waits for the job's timeout and a
  minute.
- `MYBEAST_ERRORS_DIED_JOBS=false` keeps no marks.

**A key in an error.** Nothing to set: it changes by itself with the update.

- A key in an error leaves as its kind, `[secret:stripe]`, never the key: Stripe, AWS, GitHub, Slack, OpenAI,
  Anthropic, Google, Telegram and Paddle keys, a private key, a JWT and My Beast's own. Before any other rule, in
  every text, source lines included, a quoted value in SQL (`Duplicate entry [secret:stripe] for key ?`) and a path's
  segment. The issue then says which key to rotate and where it was.

**Flaky or broken.** A queued job's events carry its uuid (`context.job.uuid`), and the event of the exception that
failed a try says how it ended: `ended` is `retried` (with `retry_in`, the seconds to the next try, where Laravel says
so) or `failed`. A job that works on try 2 or later leaves a note, sent by the flush to `POST /v1/jobs`
(`schemas/v1/job-recoveries.schema.json`) - never from the job itself, never counted against the month. A service from
before that door answers 404: the notes are then dropped. `MYBEAST_ERRORS_JOBS=false` turns it off.

**A page left on an old release.** Nothing changes until a page's `@mybeast/errors` sends it.

- The receive route takes a page's `old_page` (a page still on an old release that couldn't load a file of its own
  code, `@mybeast/errors`' `reloadOldPages`) and passes on its `by`, `file` and `reloaded`, checked as the service
  checks them. Another field inside it is no refusal, as at the service, and isn't passed on.

**Another service's failure, told from your app's own.** An exception that carries the call it made - Laravel's HTTP
client, Guzzle, Stripe's, OpenAI's and Anthropic's SDKs, a Symfony HTTP client response - now sends that call's host
alone and its status (`call: {host, status}` on the exception), never its path, query, headers or body, and never an
IP address. Grouping does not change.

**Which server.** Every error, the check-in and the scheduler's report name the server, pod or container they came
from: `MYBEAST_ERRORS_SERVER` (`worker-3`), else the host name; `false` sends none. A person's own computer - the
`local` or `development` environment, macOS, Windows - sends none by itself: its host name is often its owner's.
Until now only the scheduler's report named the host, always. README: "Which server".

**A release's packages.** This changes by itself with the update: the release step sends a little more.

- `mybeast:errors-release` sends the packages the release runs with "this release is live": names and versions from
  `composer.lock` (what runs in production) and the front end's `package-lock.json`, `pnpm-lock.yaml` or `yarn.lock`
  (whole: its build bundles what devDependencies name), each marked when the app asks for it itself or it is only for
  development. Never an address, a hash or a token from a lock file.
- Errors compares them with the release live before it in the same environment: an issue the release brought names
  the packages that changed, the ones its stack goes through first, and the command prints what changed.
- `--packages-dev` adds Composer's development packages, `--lock=<file>` names the lock files instead (again for
  each), `--no-packages` sends none.
- Bounded as the service takes it - 5,000 packages, under its 1 MB -, what the app asks for itself first; a cut list
  says so. A lock file that can't be read is said and left out; a list the service refuses is said, and the release
  is said live again without it. A service that doesn't read packages yet ignores them.

**Counts.** On by itself with the update, while errors are sent; `MYBEAST_ERRORS_COUNTS=false` switches it off.

- Every request is counted by its route's pattern and its status (each 4xx by itself), every queued job's attempt by
  its class and how it ended, minute by minute, and sent every minute to `POST /v1/counts`
  (`schemas/v1/counts.schema.json`): Errors says from them whether a fix held ("Confirmed fixed") and when a route's
  4xx jumped after a release. Never a path, an id or who it was; never counted against the month.
- About 1.5 µs before the response and 3 µs after it per request, 3 µs per queued job (README, "Counts").

**A failed job's error at once.** This changes by itself with the update.

- A queued job's own exception goes before the worker takes the next job. Laravel reports it once the job has ended,
  after the send that follows each job, so it went with the end of the next job or the minutely flush - and on a
  worker with no scheduler and a quiet queue, the error of a job that failed for good waited for the next job. Between
  jobs nothing is read when nothing waits, and a service that is away is not asked again within its quiet minute.

**A closure in a route file, one issue wherever the app lives.** Nothing to set: it changes by itself with the update.
PHP 8.4 names a closure at a file's top - a route's in `routes/web.php`, a scheduled one or a command in
`routes/console.php`, one in `bootstrap/app.php` - with the file's absolute path. A frame now names it from the app's
root, as it names its file: `{closure:routes/web.php:97}`, not `{closure:/var/www/releases/42/routes/web.php:97}`.
With the path, every release folder a deploy tool makes (Envoyer, Deployer) and every server that keeps the app in a
folder of its own made the same error a new issue, and no regression was found. Errors now groups the older packages'
names the same way too.

## 0.2.0 - 2026-12-02

**What leaves the server, and receiving.** Nothing of this changes until one of its lines is written.

- `MYBEAST_ERRORS_SENDS` says what leaves the server: `full` (as before), `no_person` (what broke, without who it
  happened to and without the ids in its texts and its path) or `nothing` (no call to My Beast at all).
- `MYBEAST_ERRORS_RECORD_CHANNEL` names a log channel every report is written to, whole, before anything is sent.
- `MYBEAST_ERRORS_RECEIVE=true` adds a route that takes the pages' errors at this app's own address
  (`mybeast/errors/v1/browser-errors`), reads who it was from the client token, and passes each on with the server
  secret. `clientConfig()` and `guestConfig()` then give the page this app's address. A visitor's address no longer
  reaches My Beast.
- After a send that got no answer, a request doesn't try again for a minute: with the line to My Beast cut, each
  error held a PHP worker for three seconds.
- Under `no_person`, what the app's own code added (tags, `Errors::context`, a breadcrumb's facts, a fingerprint)
  goes with its ids out too, and an error that had a person says so (`person: withheld`): its issue reads "People
  aren't counted here".
- The receive route takes everything a page's report may hold: what the page's own code said too - its level, its
  tags, its own grouping, what an error was thrown because of, and a report in words (`captureMessage`). Under
  `no_person` those go with their ids out, as a server's do.
- `mybeast:errors-test` says what is sent, where the record is kept and whether receiving is on, and why not.
- README: "Receive at your own address".

**Sending.** This changes by itself with the update.

- **A server with no scheduler sends everything.** Until now only the scheduler's `mybeast:errors-flush` sent what a
  request could not (the service away, a burst past 100 events), the performance samples and the hourly check-in.
  With no scheduler - or one in another container - errors waited for the next request that had an error of its
  own, performance was never sent, and Errors called the environment quiet three hours after each error. The end
  of a request, a job or a command now does that part, at most once in 15 seconds and after the response
  (`catch_up_seconds`). Where the scheduler runs the flush, nothing changes.
- **A request that dies of a fatal error is reported and sent**: out of memory, out of time. For one out of memory
  the memory limit is raised by 16 MB as it ends (`out_of_memory_room_mb`), by a step Composer's autoloader
  registers before Laravel's own - `composer dump-autoload` runs with the update, as always.
- **Only My Beast's own answer is a yes.** A redirect is never followed, and an answer that is not the service's
  (a page of something in front of it: a gate, a captive portal, a host's "moved" page) takes nothing: what was
  sent waits in its spool and the log says what answered. Until now such an answer with a 200 emptied the spool.
- A check-in says what made it (`by`: `schedule`, `request`, `job`, `command`), and the scheduler runs
  `mybeast:errors-flush --scheduled`. Errors expects an hourly check-in only from an environment whose scheduler
  sends one. A new release checks in at once, not within the hour.
- **Scheduled tasks are watched by themselves**: each run of a task on Laravel's scheduler and the schedule itself
  go to Errors, which says so when a task did not run, failed or keeps being skipped (`MYBEAST_ERRORS_TASKS=false`:
  not watched).
- **A Livewire request is named by its component and method** (`livewire admin.orders-table::delete`), in an
  error's transaction, its tags and in Performance. By its route, every error of a Filament back office was "the
  same place".
- **More steps before an error**: outgoing calls (host, scrubbed path, status, time), e-mails and notifications
  sent (by class), jobs queued; 50 steps a run, 30 before.
- **A job on the sync queue no longer wipes its request's steps.** It ran "in a worker" as far as the SDK knew, so
  the trail started again in the middle of the request.
- **From the app's own code**: `Errors::tag()`, `tags()`, `context()`, `breadcrumb()`, `fingerprint()`,
  `Errors::message()`, and `Errors::capture($e, level:, tags:, fingerprint:)`.
- **A console run is named by its command alone.** An error reported before the command started (a provider's
  boot) was named by the first two words of the command line, so an argument - an e-mail, a token - could travel
  in the event's `transaction`. Now `artisan users:reset-password`, or `artisan` for anything that is no command's
  name.

## 0.1.1 - 2026-11-01

- A signed-in person's error on a page without the `auth` middleware names them. Nothing had loaded the user when
  the error was reported, so it went without anyone, and its issue said "0 customers hit". The id now comes from the
  session, still without a query. The token route (`token_url`) gets it the same way.
- The README's `identifyUsing` and browser config examples start from the id alone. `account` and `internal` are
  for users that have them: a fresh app's `is_staff` is null, and null is no `internal`.
- `mybeast:errors-release`'s description names My Beast Errors, not an old host.

## 0.1.0 - 2026-11-01

The first release.
