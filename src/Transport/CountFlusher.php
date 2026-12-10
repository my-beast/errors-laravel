<?php

declare(strict_types=1);

namespace MyBeast\Errors\Laravel\Transport;

use Illuminate\Support\Facades\Log;
use MyBeast\Errors\Laravel\Capture\Spool;
use Throwable;

/**
 * Sends the exact counts (Counts\Counter) to POST /v1/counts, from the minutely flush - or, where no scheduler runs
 * that, from the end of a later request (CatchUp) -, never while a request waits.
 *
 * A minute's file is taken once the minute has ended and GRACE seconds more have passed, so a write that began in it
 * has ended: renamed first, then locked, then summed into one batch with an id of its own and put in a spool of
 * batches before the file is removed. The id is made from the minute's file and what it holds, so a process that
 * died between the two makes the very batch again and the service takes it once. A batch waits in the spool until
 * the service has answered it.
 */
final class CountFlusher
{
    /** A batch holds one minute; more lines than this are cut into batches of this many. */
    private const BATCH = 5000;

    private const GRACE = 10;

    /** Counts older than this are dropped while gathering, unsent: the service would refuse them anyway. */
    private const KEPT_DAYS = 7;

    private const SAID = 'said';

    public function __construct(
        private readonly string $directory,
        private readonly Spool $batches,
        private readonly ?ServiceClient $client,
        private readonly string $environment,
    ) {}

    /** Ended minutes not gathered yet, and batches not sent. */
    public function waiting(?int $now = null): int
    {
        return $this->client === null ? 0 : count($this->ended($now ?? time())) + $this->batches->count();
    }

    /** @return int how many batches went out (one a minute of a server) */
    public function flush(int $timeout = 15, int $maxBatches = 10, ?int $now = null): int
    {
        if ($this->client === null) {
            return 0;
        }

        $this->gather($now ?? time());
        $client = $this->client;

        return $this->batches->drain(function (array $batches) use ($client, $timeout): bool {
            try {
                $result = $client->sendCounts($batches[0], $timeout);
            } catch (TransportFailed $e) {
                $this->sayOnceAnHour('My Beast errors: request counts wait to be sent', ['reason' => $e->getMessage()]);

                return false;
            }

            $refused = is_array($result['refused'] ?? null) ? $result['refused'] : [];

            if ($refused !== []) {
                // One line an hour, whatever repeats: a route past the project's room is refused every minute.
                $this->sayOnceAnHour('My Beast errors: the service refused some request counts', ['refused' => count($refused), 'first' => $refused[0]]);
            }

            return true;
        }, 1, $maxBatches);
    }

    /** Sums each ended minute into its batch. One process at a time; a busy lock leaves it to the next flush. */
    public function gather(?int $now = null): void
    {
        $now ??= time();

        if (! is_dir($this->directory)) {
            return;
        }

        $lock = @fopen($this->directory.'/.gather.lock', 'c');

        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            return;
        }

        try {
            foreach ($this->ended($now) as $file) {
                if (! $this->take($file, $now)) {
                    return; // The spool of batches is full: the minutes wait.
                }
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Minutes that ended GRACE seconds ago or more, oldest first - and any a process left half taken.
     *
     * @return list<string>
     */
    private function ended(int $now): array
    {
        if (! is_dir($this->directory)) {
            return [];
        }

        // The last minute that ended GRACE seconds ago: its name, and every name up to it.
        $last = gmdate('YmdHi', $now - 60 - self::GRACE);
        $files = [];

        // A half-taken one comes second, so it is the one taken first: a new file of its minute waits for the next round.
        foreach (array_merge(glob($this->directory.'/*.counts') ?: [], glob($this->directory.'/*.counts.taking') ?: []) as $file) {
            $minute = substr(basename($file), 0, 12);

            if (strlen($minute) === 12 && ctype_digit($minute) && (strcmp($minute, $last) <= 0 || str_ends_with($file, '.taking'))) {
                $files[$minute] = $file;
            }
        }

        ksort($files);

        return array_values($files);
    }

    /** @return bool false when the batch could not be kept */
    private function take(string $file, int $now): bool
    {
        $minute = substr(basename($file), 0, 12);
        $taking = $this->directory.'/'.$minute.'.counts.taking';

        // Renamed first: a process that opened the file before keeps writing into it, and the lock waits for it.
        if ($file !== $taking && ! @rename($file, $taking)) {
            return true;
        }

        $handle = @fopen($taking, 'r');

        if ($handle === false) {
            return true;
        }

        try {
            flock($handle, LOCK_SH);
            $lines = stream_get_contents($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        $at = \DateTimeImmutable::createFromFormat('!YmdHi', $minute, new \DateTimeZone('UTC'));

        if ($at === false || $lines === false || $at->getTimestamp() < $now - self::KEPT_DAYS * 86400) {
            @unlink($taking);

            return true;
        }

        $counts = $this->sum($lines, $at->format('Y-m-d\TH:i:00\Z'));
        $salt = $this->salt();

        foreach (array_chunk($counts, self::BATCH) as $part => $chunk) {
            $id = self::uuid(hash('sha256', $salt."\n".$minute."\n".$part."\n".$lines));

            if (! $this->batches->write(['id' => $id, 'environment' => $this->environment, 'counts' => $chunk])) {
                return false;
            }
        }

        @unlink($taking);

        return true;
    }

    /**
     * The lines of a minute, `{count}\t{kind}\t{status}\t{release}\t{name}`, as the contract's entries: one each of
     * kind, name, status and release, their counts added up.
     *
     * @return list<array<string, mixed>>
     */
    private function sum(string $lines, string $minute): array
    {
        $sums = [];

        foreach (explode("\n", $lines) as $line) {
            $parts = explode("\t", $line, 5);

            if (count($parts) !== 5 || ! ctype_digit($parts[0]) || ! in_array($parts[1], ['request', 'job'], true)) {
                continue;
            }

            $key = $parts[1]."\t".$parts[2]."\t".$parts[3]."\t".$parts[4];
            $sums[$key] = ($sums[$key] ?? 0) + (int) $parts[0];
        }

        $counts = [];

        foreach ($sums as $key => $count) {
            [$kind, $status, $release, $name] = explode("\t", (string) $key, 4);

            if ($count < 1 || ($kind === 'job' && $name === '')) {
                continue;
            }

            $counts[] = [
                'minute' => $minute,
                'release' => $release === '' ? null : mb_substr($release, 0, 64),
                'kind' => $kind,
                'name' => $name === '' ? null : $name,
                'status' => $status,
                'count' => min($count, 10_000_000),
            ];
        }

        return $counts;
    }

    /**
     * This server's own: two servers with the same counts in the same minute must not make the same batch. Kept
     * beside the minutes, made once.
     */
    private function salt(): string
    {
        $salt = $this->batches->note('salt');

        if ($salt === null || strlen($salt) < 32) {
            $salt = bin2hex(random_bytes(16));
            $this->batches->setNote('salt', $salt);
        }

        return $salt;
    }

    /** A UUID's shape (version 8: made from a hash) of the first 128 bits of a sha256. */
    private static function uuid(string $hash): string
    {
        $hex = substr($hash, 0, 32);
        $hex[12] = '8';
        $hex[16] = dechex(8 | (hexdec($hex[16]) & 3));

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20, 12);
    }

    /** @param  array<string, mixed>  $context */
    private function sayOnceAnHour(string $message, array $context): void
    {
        $at = $this->batches->stamped(self::SAID);

        if ($at !== null && $at > time() - 3600) {
            return;
        }

        $this->batches->stamp(self::SAID);

        try {
            Log::warning($message, $context);
        } catch (Throwable) {
            // A log that cannot be written must not stop the flush.
        }
    }
}
