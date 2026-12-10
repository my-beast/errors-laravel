# Payload contract

Every payload a host and the Errors module of services exchange has a JSON Schema here, by version (`v1/`). The
module (`services/schemas/errors`) is the source; each SDK keeps a copy under its own `schemas/` and a test fails when
the copy differs from this one (when services/ is there). Change a schema only together with the module and both
SDKs. Paths are below `MYBEAST_ERRORS_URL` (`…/errors`).

| File | What |
|---|---|
| `v1/client-token.schema.json` | The claims of a client token (the browser's proof of who and what) |
| `v1/client-token-header.schema.json` | Its JWT header: HS256, `kid` = the signing key's public id |
| `v1/fixtures/client-token.json` | One token, fixed: the PHP SDK must mint it byte for byte, the service accept it, the JS SDK read it |
| `v1/error-event.schema.json` | One error from a server SDK (`POST /v1/errors`, batches of up to 100, gzip) |
| `v1/browser-error.schema.json` | One error from a page (`POST /v1/browser-errors?key=…&t=…`, text/plain) |
| `v1/relayed-browser-errors.schema.json` | Pages' errors the host received itself and passes on (`POST /v1/relayed/browser-errors`, batches of up to 100, gzip) |
| `v1/transaction.schema.json` | One measured request or job, when the host turned performance on (`POST /v1/transactions`, batches of up to 100, gzip) |
| `v1/checkin.schema.json` | A host saying it can reach the service (`POST /v1/checkins`): its scheduler's hourly beat, or - `by` - the end of a request, a job or a command on a host with no scheduler |
| `v1/task-report.schema.json` | What a host's scheduler ran, and what its schedule holds (`POST /v1/tasks`, up to 200 runs, gzip) |
| `v1/job-recoveries.schema.json` | Queued jobs that failed a try and worked on a later one (`POST /v1/jobs`, up to 200 notes, gzip): never counted against the month; a failed try's own event says how it ended (`context.job.ended`, `retry_in`) |
| `v1/counts.schema.json` | Exact counts of what a host served and ran, minute by minute: requests by route pattern and status, queued jobs' attempts by class (`POST /v1/counts`, a minute of a server a batch, up to 5,000 entries, gzip) |
| `v1/webhook.schema.json` | What the service asks a host to do (`issue.notify`), and how it is signed |
| `v1/release.schema.json` | A release went live in an environment, and the packages its lock files name (`POST /api/v1/releases`) |

A batch (`POST /v1/errors`, `/v1/transactions`) is answered 202 `{"accepted", "duplicates", "filtered", "refused":
[{"event_id" | "id", "reason"}]}`: a refused one never fits and is not sent again; `filtered` counts the events that met
a filter the project set at the door (its Errors settings) and were dropped - not stored, not counted against the
month, nothing for the SDK to do. Past the project's monthly limit (its package's
`events_per_month`, `transactions_per_month`) the rest of the month's are refused as `monthly-limit` until the 1st (UTC):
the SDK drops them and says so once a month. A page's error past it is answered 202 and dropped.

Recordings are sessions.my-beast.com's (its own `schemas/`).

## A page on an old release

A page opened before a deploy runs the release it was opened on; when it then loads a part of the app it hasn't loaded
yet and the deploy removed that release's files, the load fails. The page's report says so with `old_page` (`by`,
`file`, `reloaded`), once a page load; its `release` is the page's own.

- When another release began in that environment (a deploy said it went live, else it was first heard) before the
  report, the page was an old one: every such report of the release goes to one issue, "Pages still on release … after a
  deploy" (the fingerprint `mybeast|old-page|<release>`), with the tag `reloaded: yes|no`. It is never a regression of
  another issue, tells nobody it opened unless the project's Errors settings say so, and resolves itself an hour after
  its last report.
- With no newer release, or no release, the report goes where its error always went, `old_page` kept beside it: the
  release itself may lack the file.
- A project's own rule that drops "ChunkLoadError" meets the report as the page sent it, first.

## Which server

An error event, a check-in and a task report name the server they come from by one name (`server`; a task report's
`host`): what `MYBEAST_ERRORS_SERVER` says (`worker-3`), else the host's name - and nothing on a person's own
computer (the `local` or `development` environment, macOS, Windows), whose name is often its owner's. A name is 1-64
of letters, digits and `. _ : -`. The service keeps it on the event, and which servers it heard in each hour - from
all three, with what each was seen doing (requests, queued jobs) and at which release -, so an issue's page can say
how its events split over the servers and whether one alone has them while the others did the same work.

## A page's errors, received by the host

A host may receive its pages' errors at its own address, write them down there first, and pass them on
(mybeast/errors-laravel's receive route; `../../../RECEIVER.md`). Its server then sends them here:

`POST /v1/relayed/browser-errors`, with the server secret, `{"reports": [...]}`, gzip when it says so.

- Each report is the page's own body with what the host knows about it: `received_at`, the `environment`, the
  page's `agent` and `origin`, and who it was (`subject`, `account`, `internal`), which the host read from the page's
  client token. The server secret vouches for all of it, as it does for an event on `/v1/errors`.
- It goes the way a page's own report goes: the stack is mapped with the release's source maps, the platform is the
  browser, the fingerprint is the same. So one error is one issue whichever door it came by.
- The event's time is `received_at`. Ahead of the service's clock it is placed at now. Older than the project keeps
  events, the report is refused.
- A report needs an `event_id`: the host gives it one when the page sent none. Sent again, it is a duplicate.
- `person: "withheld"` says the host knows who it was and keeps that at home. Such a report names no subject and no
  account (one that does is refused), and Errors' pages say people aren't counted for it. A server's own event on
  `/v1/errors` says the same with the tag `person: "withheld"` (`context.tags`), as mybeast/errors-laravel does
  under `MYBEAST_ERRORS_SENDS=no_person` for an error that had a person.
- The `origin` is kept as a tag and not checked against the project's list: the host checked it against its own.
- Nothing is read from the request itself: no address, no `User-Agent`, no `Origin`.
- It meets the project's filters as a page's own report does - an extension's code, a script a browser adds, a robot,
  a rule of the project's own - by what the host passed on. A host that cuts the `agent` down to the browser and the
  system leaves a robot's name out, so a robot's report is not known for one here.
- Answered as a batch, 202 `{"accepted", "duplicates", "filtered", "refused": [{"event_id", "reason"}]}`: here a
  host hears `monthly-limit`, which a page never does.
- A batch of these is not a sign of life of the server: only `/v1/errors` and `/v1/checkins` are.

## Another service's failure

Errors tells another service's failure from the app's own: a timeout, a failed connection, a 5xx or a 429 from a
service the app calls is that service's side; a 4xx stays the app's - it is the service's answer to what the app
asked. It reads, outermost exception first:

- the exception's class - Laravel's `ConnectionException`, Guzzle's, Symfony's, those of Stripe's, AWS's, OpenAI's,
  Anthropic's and Resend's SDKs - and, in a vendor's namespace, whose it is;
- the host its message names, never the path or the query;
- its `call` (`{host, status}`), which mybeast/errors-laravel reads off the exception's own request and response;
- the last outgoing step before it: a server's `call` step (`METHOD host/path`, `data.status`), a page's or a Node
  process's `http` step - with `data.host` for another origin's, which @mybeast/errors sends.

A host of the app's own site (its project's origins) or of its own network (`localhost`, `.internal`, a private
address) is never another service, and an IP address is never kept. Grouping does not change: whose side it failed on
is the event's and its issue's, not the fingerprint's.

## Exact counts

`POST /v1/counts`, with the server secret, `{"id", "environment", "counts": [...]}`, gzip when it says so
(`v1/counts.schema.json`). mybeast/errors-laravel sums them in the process and sends a minute of a server a batch,
from its minutely flush.

- An entry is a minute (UTC), a release, a kind (`request`, `job`), a name and a status, and how many. A request's
  name is its route's pattern as the SDK says a request elsewhere - `"POST /orders"`, `"GET /posts/{post}"`, a Livewire
  call `"LIVEWIRE admin.orders-table"` -, never a path with its ids; `null` for the requests no route answered, in one
  bucket, with no path. A job's name is its class. A request's status is each 4xx by itself and `1xx`, `2xx`, `3xx`,
  `5xx` as classes; a job's attempt is `processed` or `failed`.
- Kept by environment, release, name, status and hour, as long as the project keeps events. Never counted against the
  month, and not a sign of life: only `/v1/errors` and `/v1/checkins` are.
- A batch's `id` taken before: every entry is a duplicate. The SDK makes it from the minute and what it holds, so a
  minute sent twice counts once.
- A project holds so many names and statuses (`errors.counts.max_keys`, 2,000 a project): an entry for one more is
  refused as `no-room`, the rest are kept. Older than 7 days, or than the project keeps events: `too-old`. Ahead of
  the service's clock: placed at now.
- Answered 202 `{"accepted", "duplicates", "refused": [{"name", "reason"}]}`; a refused entry never fits and is not
  sent again.

## The host's server API

With the server secret (`Authorization: Bearer sk_….…`). An id is 1-64 of `A-Z a-z 0-9 . _ : -` (any other: 404, and the
SDK answers 0 without asking); erasing again answers 0. An erasure's audit row never keeps the id it erased.

| Call | What | Answer |
|---|---|---|
| `POST /api/v1/releases` `{version, environment, packages?}` | A release is live in an environment: the "it's fixed" notices waiting for a newer one go out; with `packages`, what it runs (`v1/release.schema.json`, below) | 200 `{"version", "environment", "notified": n, "packages"?}` |
| `PUT /api/v1/releases/{version}/files/{sourcemap\|font}/{name}` | A release's source map (or font), the raw bytes | 201 `{"name", "size", "sha256"}` |
| `DELETE /api/v1/subjects/{subject}` | Every error event of the person (the identity's subject), their notices, and their entries in webhook deliveries | 200 `{"erased": n}` |
| `DELETE /api/v1/accounts/{account}` | Every error event of the account (the identity's account), whoever it happened to, and its people in webhook deliveries | 200 `{"erased": n}` |

## A job that died

A queued job whose process ended while it ran - killed by the kernel or its container past its memory, by its worker
past `--timeout`, by a stop that didn't wait, or by `exit()` in its code - raises no error. mybeast/errors-laravel
leaves a mark while each job runs, and a mark whose process is gone is reported once, at the next worker's start or
by `mybeast:errors-flush`, as an event on `/v1/errors`:

- `exception_class` and its one exception's `class` are `JobDied`, a word the contract keeps for it (as `Message` is
  a report in words); no frames; `level` `fatal`; `transaction` `job <class>`; `fingerprint` `["died", <class>]`, so
  a job's deaths are one issue, whatever ended them. The same death has the same `event_id`: reported again, it is a
  duplicate.
- `message`: "Died while running App\Jobs\ImportFeed (try 2): the process was killed and raised no error. It ran at
  least 41 s and held 512 MB at its last step". Its issue's title is the job's alone: "Died while running
  App\Jobs\ImportFeed".
- `context.job` as any of the job's errors carries it (`name`, `queue`, `connection`, `attempt`, `max_tries`), and
  `died_before`: how many of its earlier tries this server saw die. The job's other errors carry `died_before` too -
  Laravel's `MaxAttemptsExceededException` above all, how a job that kept dying ends.
- `context.died`, what the mark knew: `how` (`killed`, `timed_out`, `exited`, `fatal`, `stopped`), `ran_seconds`,
  `started_at`, `last_seen_at`, `memory_start_mb`, `memory_mb` (at its last step), `peak_mb`, `memory_limit_mb`
  (PHP's; none: no limit), `container_memory_mb`, `worker_memory_mb` (the worker's `--memory`), `timeout`,
  `retry_after`, `stopping` (the signal its worker was told to stop by), `pid`, `found_by` (`worker`, `flush`). Any
  of them may be missing. Never the machine's name: the mark keeps it, for telling its own server's marks from
  another's. `context.breadcrumbs`: the job's last steps the mark kept, up to 20.
- `server`, as on any event ("Which server"): the server the job ran on, by the name its errors carry, written into
  the mark when the job started - never the name of whoever found the mark. None from a person's own computer.
- A project takes them once its admin turns on "Jobs that died" in its Errors settings. Until then each is dropped at
  the door and counted in `filtered`, as a filter's drop is.

## A release's packages

A release names a commit; after a deploy the cause of a new error is as often a package that changed with it. So the
step that says a release is live may send what it runs (`v1/release.schema.json`): mybeast/errors-laravel's
`php artisan mybeast:errors-release` reads `composer.lock` (and `composer.json`, for what the app asks for itself) and
the front end's `package-lock.json`, `pnpm-lock.yaml` or `yarn.lock`; `mybeast-errors release` (cli) does the same for
any app, a Node one first.

- **Names and versions only**: never a lock file's addresses (a private registry's, a git remote's with its token),
  hashes or anything else in it. A branch is its name and the start of its commit (`dev-main a1b2c3d`); an npm
  package from git is `git a1b2c3d`.
- **What runs in production**, and a front end whole: Composer's development packages only when asked, while a
  Laravel app's front-end lock is sent whole - its build bundles what its devDependencies name -, each development
  package marked and the lists that hold them named (`dev`). `mybeast-errors release` sends a Node app's development
  packages only when asked (`--dev`). Two releases are compared on what both lists hold, so a release sent with them
  and one without still compare.
- **Bounded**: 5,000 packages and a 1 MB body. A host with more keeps the ones the app asks for itself first, then by
  ecosystem and name, as many as fit, and says `cut`; a cut list tells versions that changed and never a package
  added or removed.
  Over the bounds, or a list the rules refuse: 413 or 422 `{"message", "field": "packages"}`, and nothing is marked -
  the SDK says the release is live again without the list, so a deploy never stops for it.
- **Kept once**: the first list a release sends in an environment stays its list there; the same list again (a
  release that changed no package) is kept once for the project. A release that never sent one is as before.
- **Compared once**, when its list first comes: with the release live just before it in the same environment. That
  release sent no list, or there was none: nothing is compared, and nothing is said on an issue's page. Each package
  that changed is `added`, `removed`, `up` or `down` (by its ecosystem's rules: Composer's, semver's; `major`,
  `minor` or `patch` by the first number that moved), or `other` (a branch, two copies where there was one).
- **The answer** adds `packages`: `count` (packages kept for the release here), `first` (false: a list was kept
  before, as on a deploy of the same release again), `before` (the release live before it, or null), `compared`, `cut`
  and the counts.
- **Where it shows**: an issue first seen in a release that changed packages says so among its facts, the packages
  its stack goes through first ("guzzlehttp/guzzle 7.9.2 → 7.10.0 is in this stack"), then the major steps; the same
  in the tools' issue (`packages`, and its text). The releases list has a column of them, and each release a page of
  its changes.
