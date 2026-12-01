<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Capture;

/**
 * What happened just before the error: the last N queries (SQL with placeholders - never the values), log lines,
 * outgoing calls and lifecycle steps, plus the "transaction" - the route, job or command that was running - and
 * what the host's own code said of this run: its tags, its facts, how to group it. A bounded ring buffer, one per
 * process; queue workers live long, so it is reset at the start of every job.
 */
final class Breadcrumbs
{
    /** @var array<int, array{at: float, category: string, message: string, data?: array<string, mixed>}> */
    private array $items = [];

    private int $added = 0;

    private ?string $transaction = null;

    /** @var array<string, array<string, mixed>> */
    private array $context = [];

    /** The host's own tags for this run (Errors::tag). @var array<string, string> */
    private array $tags = [];

    /** The host's own facts about this run, by name (Errors::context). @var array<string, array<string, mixed>> */
    private array $facts = [];

    /** @var list<string>|null */
    private ?array $fingerprint = null;

    public const TAG = '/^[a-z][a-z0-9_.-]{0,31}$/';

    private const MAX_TAGS = 20;

    private const MAX_FACTS = 10;

    public function __construct(private readonly int $max = 30) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  bool  $scrub  false only for text that cannot hold values (SQL with placeholders) - it runs on every
     *                       query, so it must be cheap
     */
    public function add(string $category, string $message, array $data = [], bool $scrub = true): void
    {
        if ($this->max < 1) {
            return;
        }

        $crumb = [
            'at' => microtime(true),
            'category' => $category,
            'message' => $scrub ? Scrubber::text($message, 400) : mb_strimwidth($message, 0, 400, '…'),
        ];

        if ($data !== []) {
            $crumb['data'] = $data;
        }

        // Slot = crumb number modulo $max: the oldest is overwritten in place.
        $this->items[$this->added % $this->max] = $crumb;
        $this->added++;
    }

    /** @return list<array<string, mixed>> oldest first, `at` as H:i:s.v */
    public function all(): array
    {
        $oldest = $this->added > $this->max ? $this->added % $this->max : 0;
        $ordered = $oldest === 0
            ? array_values($this->items)
            : [...array_slice($this->items, $oldest), ...array_slice($this->items, 0, $oldest)];

        return array_map(fn (array $crumb): array => ['at' => self::clock($crumb['at'])] + $crumb, $ordered);
    }

    public function setTransaction(?string $transaction): void
    {
        $this->transaction = $transaction === null ? null : mb_substr($transaction, 0, 255);
    }

    public function transaction(): ?string
    {
        return $this->transaction;
    }

    /** @param  array<string, mixed>  $context */
    public function setContext(string $key, array $context): void
    {
        $this->context[$key] = $context;
    }

    /** @return array<string, array<string, mixed>> */
    public function context(): array
    {
        return $this->context;
    }

    /**
     * One of the host's own tags: a fact to tell events apart by (`region`, `plan`). Never a person. A name that is
     * not one (schemas/v1: a lower-case word of up to 32) and anything past the twentieth is dropped without a word:
     * tagging must never break what it describes.
     */
    public function tag(string $name, string|int|float|bool|null $value): void
    {
        if ($value === null) {
            unset($this->tags[$name]);

            return;
        }

        if (preg_match(self::TAG, $name) !== 1 || (! isset($this->tags[$name]) && count($this->tags) >= self::MAX_TAGS)) {
            return;
        }

        $this->tags[$name] = is_bool($value) ? ($value ? 'true' : 'false') : Scrubber::text((string) $value, 200);
    }

    /** @return array<string, string> */
    public function tags(): array
    {
        return $this->tags;
    }

    /**
     * The host's own facts about this run, under a name ("order": its state, its step). Kept shallow and small, and
     * scrubbed as text is; values that are not plain (objects, closures) are named by their type.
     *
     * @param  array<array-key, mixed>|null  $facts  null takes the name away
     */
    public function describe(string $name, ?array $facts): void
    {
        if ($facts === null) {
            unset($this->facts[$name]);

            return;
        }

        if (preg_match(self::TAG, $name) !== 1 || (! isset($this->facts[$name]) && count($this->facts) >= self::MAX_FACTS)) {
            return;
        }

        $this->facts[$name] = self::plain($facts, 2);
    }

    /** @return array<string, array<string, mixed>> */
    public function facts(): array
    {
        return $this->facts;
    }

    /** @param  list<string>|null  $parts  the host's own grouping for what this run reports; null: the service's */
    public function setFingerprint(?array $parts): void
    {
        $parts = $parts === null ? null : array_values(array_filter(array_map(fn (mixed $part): string => mb_substr((string) $part, 0, 200), array_slice($parts, 0, 10)), fn (string $part): bool => $part !== ''));

        $this->fingerprint = $parts === [] ? null : $parts;
    }

    /** @return list<string>|null */
    public function fingerprint(): ?array
    {
        return $this->fingerprint;
    }

    public function reset(): void
    {
        $this->items = [];
        $this->added = 0;
        $this->transaction = null;
        $this->context = [];
        $this->tags = [];
        $this->facts = [];
        $this->fingerprint = null;
    }

    /**
     * @param  array<array-key, mixed>  $facts
     * @return array<string, mixed>
     */
    private static function plain(array $facts, int $depth): array
    {
        $out = [];

        foreach (array_slice($facts, 0, 30, true) as $key => $value) {
            $key = mb_substr((string) $key, 0, 64);
            $out[$key] = match (true) {
                is_string($value) => Scrubber::text($value, 500),
                is_int($value), is_float($value), is_bool($value), $value === null => $value,
                is_array($value) => $depth > 1 ? self::plain($value, $depth - 1) : '[array of '.count($value).']',
                default => '['.get_debug_type($value).']',
            };
        }

        return $out;
    }

    private static function clock(float $time): string
    {
        return date('H:i:s', (int) $time).sprintf('.%03d', (int) (($time - floor($time)) * 1000));
    }
}
