<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel;

use Closure;
use Composer\InstalledVersions;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use MyBeast\Errors\Laravel\Capture\Breadcrumbs;
use MyBeast\Errors\Laravel\Capture\Contract;
use MyBeast\Errors\Laravel\Capture\ErrorReporter;
use MyBeast\Errors\Laravel\Capture\EventSink;
use MyBeast\Errors\Laravel\Capture\Identity;
use MyBeast\Errors\Laravel\Capture\IdentityResolver;
use MyBeast\Errors\Laravel\Capture\Scrubber;
use MyBeast\Errors\Laravel\Receive\Receiving;
use MyBeast\Errors\Laravel\Sending\Record;
use MyBeast\Errors\Laravel\Sending\Sends;
use MyBeast\Errors\Laravel\Testing\FakeSink;
use MyBeast\Errors\Laravel\Tokens\ClientTokenClaims;
use MyBeast\Errors\Laravel\Tokens\SigningKey;
use MyBeast\Errors\Laravel\Tokens\TokenReader;
use MyBeast\Errors\Laravel\Tokens\TokenSigner;
use MyBeast\Errors\Laravel\Transport\Flusher;
use MyBeast\Errors\Laravel\Transport\ReceivedFlusher;
use MyBeast\Errors\Laravel\Transport\ServiceClient;
use MyBeast\Errors\Laravel\Transport\TransactionFlusher;
use MyBeast\Errors\Laravel\Transport\TransportFailed;
use Throwable;

/**
 * The SDK's front door (facade `MyBeast\Errors\Laravel\Facades\Errors`): capture, the browser's config and token, flushing, the host's hooks, and a person's or an account's erasure.
 *
 * Off while the config is incomplete or malformed (or MYBEAST_ERRORS_ENABLED=false): capture() keeps nothing,
 * clientConfig() returns null - a host without the service, or with a typo in .env, keeps working.
 *
 * What leaves this server is a setting (MYBEAST_ERRORS_SENDS: full, no_person, nothing), and the pages may send their
 * errors to this app instead of the service (MYBEAST_ERRORS_RECEIVE): README, "Receive at your own address".
 */
final class Errors
{
    public const PUBLIC_KEY = '/^pk_[a-z0-9]{24}$/';

    public const SERVER_SECRET = '/^sk_[a-z0-9]{16}\.[A-Za-z0-9_-]{20,}$/';

    /** A person's or an account's id as the service takes it (schemas/v1: `subject`, `account`, `sub`, `acct`). */
    private const ID = '/^[A-Za-z0-9._:-]{1,64}$/';

    private ?TokenSigner $signer = null;

    private bool $resolved = false;

    private bool $faked = false;

    private bool $saidSends = false;

    /** @param  array<string, mixed>  $config  config('mybeast-errors') */
    public function __construct(
        private readonly Application $app,
        private readonly array $config,
    ) {}

    /**
     * Errors are captured: on, and either sent to the service (its URL and this server's secret) or, with
     * MYBEAST_ERRORS_SENDS=nothing, kept in the record at home alone.
     */
    public function capturing(): bool
    {
        if ($this->faked) {
            return true;
        }

        if (! $this->switchedOn()) {
            return false;
        }

        return match ($this->sends()) {
            Sends::NOTHING => $this->app->make(Record::class)->kept(),
            null => false,
            default => $this->canSend(),
        };
    }

    /** Reports leave for the service: captured, with its URL and this server's secret, under a setting that lets them. */
    public function sending(): bool
    {
        return ! $this->faked && $this->canSend();
    }

    /**
     * What goes on to the service: Sends::FULL, NO_PERSON or NOTHING. Null for a word that is none of them, and the
     * SDK is then off - a typo must not send -, said once in the log.
     */
    public function sends(): ?string
    {
        $sends = Sends::read($this->config['sends'] ?? null);

        if ($sends === null && ! $this->saidSends) {
            $this->saidSends = true;
            Log::warning('My Beast errors: MYBEAST_ERRORS_SENDS is none of full, no_person, nothing - nothing is captured or sent until it is.');
        }

        return $sends;
    }

    /** Receiving the pages' errors at this app's own address (MYBEAST_ERRORS_RECEIVE): its settings, and why it is off. */
    public function receiving(): Receiving
    {
        return $this->app->make(Receiving::class);
    }

    /** Reads the client tokens this app signed, for its own receive route. Null without a signing key: everyone is a guest. */
    public function tokens(): ?TokenReader
    {
        $publicKey = (string) ($this->config['public_key'] ?? '');

        try {
            return preg_match(self::PUBLIC_KEY, $publicKey) === 1
                ? new TokenReader(SigningKey::parse((string) ($this->config['signing_key'] ?? '')), $publicKey)
                : null;
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Requests and jobs are measured and sent (the Performance tab): errors are sent, and the host turned performance
     * on (MYBEAST_ERRORS_PERFORMANCE=true). Off by default.
     */
    public function measuring(): bool
    {
        return $this->sending() && (($this->config['performance']['enabled'] ?? false) === true);
    }

    /** Browser pages get a config and a token: on, with the URL, the public key and the signing key. */
    public function enabled(): bool
    {
        return $this->signer() !== null;
    }

    /**
     * An exception the host caught and reports itself - what Laravel's `report()` does for the ones it did not.
     *
     * @param  'warning'|'error'|'fatal'|null  $level  default: error
     * @param  array<string, string|int|float|bool>  $tags  for this event alone
     * @param  list<string>|null  $fingerprint  the host's own grouping for it, instead of the service's
     */
    public function capture(Throwable $e, ?string $level = null, array $tags = [], ?array $fingerprint = null): void
    {
        if ($this->capturing()) {
            $this->app->make(ErrorReporter::class)->capture($e, $level, $tags, $fingerprint);
        }
    }

    /**
     * Something worth an issue that is no exception: "the feed came back empty", "a payout was retried 3 times".
     * Grouped by where it was said and what it says.
     *
     * @param  'warning'|'error'|'fatal'  $level
     * @param  array<string, string|int|float|bool>  $tags
     * @param  list<string>|null  $fingerprint
     */
    public function message(string $text, string $level = 'warning', array $tags = [], ?array $fingerprint = null): void
    {
        if ($this->capturing()) {
            $this->app->make(ErrorReporter::class)->message($text, $level, $tags, $fingerprint);
        }
    }

    /**
     * A fact about this request or job to tell its errors apart by: `Errors::tag('region', 'eu')`. On every event it
     * reports from here on; a job starts without the tags of the request that queued it. Never a person - who it was
     * is identifyUsing()'s. A name is a lower-case word of up to 32 characters (letters, digits, . _ -).
     */
    public function tag(string $name, string|int|float|bool|null $value): void
    {
        $this->app->make(Breadcrumbs::class)->tag($name, $value);
    }

    /** @param  array<string, string|int|float|bool|null>  $tags */
    public function tags(array $tags): void
    {
        foreach ($tags as $name => $value) {
            $this->tag((string) $name, $value);
        }
    }

    /**
     * The app's own facts about the moment, under a name: `Errors::context('import', ['file' => 'feed.xml', 'row' => 412])`.
     * Shown on the event; scrubbed as text is, kept small. Null takes the name away.
     *
     * @param  array<array-key, mixed>|null  $facts
     */
    public function context(string $name, ?array $facts): void
    {
        $this->app->make(Breadcrumbs::class)->describe($name, $facts);
    }

    /**
     * A step of the app's own among the ones before an error: "Chose the yearly plan".
     *
     * @param  array<string, string|int|float|bool|null>  $data
     */
    public function breadcrumb(string $message, array $data = []): void
    {
        $this->app->make(Breadcrumbs::class)->add('note', $message, array_filter($data, fn (mixed $value): bool => is_scalar($value) || $value === null));
    }

    /**
     * The host's own grouping for whatever this request or job reports from here on: every event with the same parts
     * is one issue. Null: the service's again.
     */
    public function fingerprint(?string ...$parts): void
    {
        $parts = array_values(array_filter($parts, fn (?string $part): bool => $part !== null));

        $this->app->make(Breadcrumbs::class)->setFingerprint($parts === [] ? null : $parts);
    }

    /** The reference of the last error captured in this request ("7F3A9C21"), for the page that says sorry. */
    public function lastReference(): ?string
    {
        return $this->capturing() ? $this->app->make(ErrorReporter::class)->lastReference() : null;
    }

    /**
     * Who an error happened to - ids only, never a name or an e-mail, and never by a query (the error may be the
     * database). Default: the signed-in user's id.
     *
     * @param  Closure(): ?Identity  $resolver
     */
    public function identifyUsing(Closure $resolver): void
    {
        $this->app->make(IdentityResolver::class)->using($resolver);
    }

    /**
     * A rule of the host's own for taking personal data out of reports, after the built-in ones.
     *
     * @param  Closure(string): string  $rule
     */
    public function scrubUsing(Closure $rule): void
    {
        Scrubber::extend($rule);
    }

    /** Sends what waits in the spools now: this server's events, and the pages' it received. @return int how many went out */
    public function flush(): int
    {
        return $this->sending()
            ? $this->app->make(Flusher::class)->flush() + $this->app->make(ReceivedFlusher::class)->flush()
            : 0;
    }

    /**
     * Tells the service this host can reach it (POST /v1/checkins): once an hour from mybeast:errors-flush, so an
     * environment with no errors can be told from one that cannot send, and at once from mybeast:errors-test. Null
     * while the SDK is off (no URL or server secret); the service's own words when it refuses.
     *
     * @param  'schedule'|'request'|'job'|'command'|null  $by  what made it: the scheduler's regular beat, whose
     *                                                         silence is news, or the end of something that ran -
     *                                                         a host with no scheduler speaks only when used
     * @return array<string, mixed>|null
     *
     * @throws TransportFailed
     */
    public function checkIn(bool $test = false, int $timeout = 10, ?string $by = null): ?array
    {
        $client = $this->client();

        if ($client === null || $this->faked) {
            return null;
        }

        $laravel = $this->app->version();

        return $client->checkIn(array_filter([
            'environment' => $this->environment(),
            'sdk' => 'laravel',
            'sdk_version' => self::version(),
            'release' => Capture\Release::current($this->config['release'] ?? null, $this->app->basePath()),
            'runtime' => mb_substr('php '.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.' · laravel '.$laravel, 0, 64),
            'server' => Capture\Server::name($this->config, $this->environment()),
            'test' => $test ?: null,
            'by' => in_array($by, ['schedule', 'request', 'job', 'command'], true) ? $by : null,
        ], fn (mixed $value): bool => $value !== null), $timeout);
    }

    /** This package's version as Composer installed it ("1.2.0", "dev-main"), or null. */
    public static function version(): ?string
    {
        try {
            return class_exists(InstalledVersions::class) && InstalledVersions::isInstalled('mybeast/errors-laravel')
                ? mb_substr((string) InstalledVersions::getPrettyVersion('mybeast/errors-laravel'), 0, 64)
                : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Whether a check-in is due: an hour after the last, and at once when the release is another than the one that
     * last checked in - so the service hears a new release within its first request, and can say whether it is clean.
     * Remembered beside the spool, with the release it was for.
     */
    public function checkInDue(): bool
    {
        $marker = rtrim((string) ($this->config['spool_path'] ?? ''), '/').'/.checkin';
        $release = (string) Capture\Release::current($this->config['release'] ?? null, $this->app->basePath());
        clearstatcache(true, $marker);

        if (is_file($marker) && filemtime($marker) > time() - 3600 && trim((string) @file_get_contents($marker)) === $release) {
            return false;
        }

        @mkdir(dirname($marker), 0775, true);
        @file_put_contents($marker, $release);

        return true;
    }

    /** Sends the performance samples that wait in their spool now. @return int how many went out */
    public function flushTransactions(): int
    {
        return $this->measuring() ? $this->app->make(TransactionFlusher::class)->flush() : 0;
    }

    /** Tests: capture into memory instead of the spool; assert on what was captured. */
    public function fake(): FakeSink
    {
        $fake = new FakeSink;
        $this->app->instance(EventSink::class, $fake);
        $this->app->forgetInstance(ErrorReporter::class);
        $this->faked = true;

        return $fake;
    }

    /**
     * What a signed-in page's browser needs - for an Inertia shared prop or a Blade layout: where to send its errors
     * and a signed token saying whose they are (ids only). Null while the SDK is off: the page then sends nothing.
     * The token's recording claims stay off - recording is the sessions product's (mybeast/sessions-laravel).
     * Never throws while a page renders: a subject that is not an id (an e-mail, a name) gives the guest's config,
     * said once in the log (Capture\Contract), and an account that is not one is left off.
     *
     * @return array{url: string, key: string, env: string, release: ?string, token?: string, expires_at?: int, token_url?: ?string}|null
     */
    public function clientConfig(string|int $subject, string|int|null $account = null, bool $internal = false, bool $test = false): ?array
    {
        $signer = $this->signer();

        if ($signer === null || $this->pageUrl() === null) {
            return null;
        }

        $subject = Contract::id($subject, 'subject');

        if ($subject === null) {
            return $this->guestConfig();
        }

        $now = Date::now()->getTimestamp();
        $claims = new ClientTokenClaims(
            subject: $subject,
            account: Contract::id($account, 'account'),
            environment: $this->environment(),
            record: false,
            mask: true,
            consentAt: null,
            internal: $internal,
            test: $test,
            issuedAt: $now,
            expiresAt: $now + $this->ttl(),
        );

        return [
            'url' => $this->pageUrl(),
            'key' => (string) $this->config['public_key'],
            'env' => $this->environment(),
            'release' => Capture\Release::current($this->config['release'] ?? null, $this->app->basePath()),
            'token' => $signer->sign($claims),
            'expires_at' => $claims->expiresAt,
            // Where the page asks for a fresh one before this runs out (Http\TokenController), when the route is there.
            'token_url' => $this->app['router']->has('mybeast.errors.token') ? $this->app['url']->route('mybeast.errors.token', [], false) : null,
        ];
    }

    /** For a guest page: errors only, no token. Null while off. @return array{url: string, key: string, env: string, release: ?string}|null */
    public function guestConfig(): ?array
    {
        if ($this->pageUrl() === null || preg_match(self::PUBLIC_KEY, (string) ($this->config['public_key'] ?? '')) !== 1) {
            return null;
        }

        return [
            'url' => $this->pageUrl(),
            'key' => (string) $this->config['public_key'],
            'env' => $this->environment(),
            'release' => Capture\Release::current($this->config['release'] ?? null, $this->app->basePath()),
        ];
    }

    /**
     * Erases everything the service keeps of one of the host's people (their account was closed, or they asked): their
     * error events, what they were told, their place in the webhook deliveries, an internal mark on them. The service
     * answers how many rows went or were emptied. Null while the SDK is off or has no server secret
     * (MYBEAST_ERRORS_SECRET) - nothing can be asked then.
     *
     * @throws ErasureFailed when the service does not confirm it: try again (a queued job with retries does)
     */
    public function eraseSubject(string|int $subject): ?int
    {
        return $this->erase('subjects', $subject);
    }

    /**
     * Erases everything the service keeps of one of the host's accounts (a team, a workspace - it was closed): every
     * error event in it, whoever it happened to, its people's place in the webhook deliveries, an internal mark on it.
     * Null while the SDK is off or has no server secret.
     *
     * @throws ErasureFailed when the service does not confirm it: try again (a queued job with retries does)
     */
    public function eraseAccount(string|int $account): ?int
    {
        return $this->erase('accounts', $account);
    }

    public function environment(): string
    {
        return Contract::environment($this->config['environment'] ?? 'production');
    }

    private function switchedOn(): bool
    {
        return ($this->config['enabled'] ?? true) === true;
    }

    /** On, with the service's address. */
    private function on(): bool
    {
        return $this->switchedOn()
            && filter_var((string) ($this->config['url'] ?? ''), FILTER_VALIDATE_URL) !== false;
    }

    /** The service can be sent to, and the setting lets a report leave. */
    private function canSend(): bool
    {
        return $this->on()
            && in_array($this->sends(), [Sends::FULL, Sends::NO_PERSON], true)
            && preg_match(self::SERVER_SECRET, (string) ($this->config['secret'] ?? '')) === 1;
    }

    /**
     * Where a page sends its errors: this app's own receive route when receiving is on, else the service. Null when
     * it may send nowhere: off; receiving asked for and not on - a page must never fall back to the service then,
     * past the very setting that was meant to hold its reports here -; or a setting other than `full` without
     * receiving: a page that sends straight to the service sends everything, whatever this server is told to hold.
     */
    private function pageUrl(): ?string
    {
        $receiving = $this->receiving();

        if ($receiving->wanted()) {
            return $receiving->on() ? rtrim((string) $this->app['url']->to($receiving->path()), '/') : null;
        }

        return $this->on() && $this->sends() === Sends::FULL ? rtrim((string) $this->config['url'], '/') : null;
    }

    /**
     * One of the service's erasing calls: its answer says how many rows went. An id the service never takes (outside
     * the contract's pattern) has nothing kept there: 0, and nothing is asked - the service would answer 404 forever.
     *
     * @param  'subjects'|'accounts'  $what
     *
     * @throws ErasureFailed
     */
    private function erase(string $what, string|int $id): ?int
    {
        $client = $this->client();

        if ($client === null) {
            return null;
        }

        if (preg_match(self::ID, (string) $id) !== 1) {
            return 0;
        }

        try {
            $erased = $client->erase($what, (string) $id)['erased'] ?? null;
        } catch (TransportFailed $e) {
            throw new ErasureFailed($e->getMessage(), previous: $e);
        }

        return is_int($erased) ? $erased : throw new ErasureFailed('The errors service did not say how many it erased.');
    }

    /** The service, asked with the server secret: null while off, without one, or while nothing is sent. */
    private function client(): ?ServiceClient
    {
        return $this->canSend()
            ? new ServiceClient(rtrim((string) $this->config['url'], '/'), (string) $this->config['secret'])
            : null;
    }

    private function ttl(): int
    {
        return max(60, min(3600, (int) ($this->config['token_ttl'] ?? 1800)));
    }

    private function signer(): ?TokenSigner
    {
        if ($this->resolved) {
            return $this->signer;
        }

        $this->resolved = true;
        $publicKey = (string) ($this->config['public_key'] ?? '');
        $signingKey = (string) ($this->config['signing_key'] ?? '');

        if (! $this->switchedOn() || $this->pageUrl() === null || preg_match(self::PUBLIC_KEY, $publicKey) !== 1 || $signingKey === '') {
            return null;
        }

        try {
            $this->signer = new TokenSigner(SigningKey::parse($signingKey), $publicKey);
        } catch (InvalidArgumentException) {
            $this->signer = null;
        }

        return $this->signer;
    }
}
